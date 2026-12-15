<?php

declare(strict_types=1);

namespace Solo\Router\Compilers;

use InvalidArgumentException;

/**
 * Compiles a route path into a key in a single pass.
 *
 * A key keeps literal bytes as they are and replaces every group with a 4-byte placeholder:
 * NUL, the group kind, and two id bytes without NUL. Equal groups share a placeholder, so
 * equal keys mean equal patterns, and the keys of different routes compare byte by byte.
 *
 * Syntax: `{name}` and `{name:regex}` parameters, `[...]` optional segments (nestable),
 * `(...)` raw regex groups with an optional trailing quantifier. Everything else is literal.
 * RegexLexer reads and validates the regexes; a raw group is matched inside a group of its own.
 * Exceptions describe the problem in the path; RouteCompiler adds the route to the message.
 * The same pass splits the path into the parts of its URL template.
 *
 * @internal
 * @phpstan-import-type TemplateParameter from \Solo\Router\Router
 */
final class PatternCompiler
{
    /** First byte of every placeholder; RouteCompiler rejects route paths that contain NUL. */
    public const string MARKER = "\0";

    /** Kind of a group that consumes exactly one whole segment: routes may share it. */
    private const string SEGMENT = "\1";

    /** Kind of a group whose span depends on what follows it: routes never share it. */
    private const string COMPLEX = "\2";

    /** Bytes that start or end a group; a path without them is static. */
    public const string SPECIAL_CHARS = '{}[]()';

    /** Conservative whitelist of regexes that cannot match "/". */
    private const string SEGMENT_SAFE = '#^(?:[\w~-]|\\\\[dws.~-]|\[-?(?:[a-z]-[a-z]|[A-Z]-[A-Z]|[0-9]-[0-9]|[\w.~]'
        . '|\\\\[dws.~-])+-?]|[?*+|)]|\((?!\?)|\(\?:|\{\d+(?:,\d*)?})*$#D';

    private readonly RegexLexer $lexer;

    /** @var array<string, string> Regex source by placeholder */
    private array $groups = [];

    /** @var array<string, string> Placeholder by kind and regex source */
    private array $placeholders = [];

    /** @var array<string, bool> */
    private array $segments = [];

    /** A path without groups or parameters is matched by a plain lookup. */
    public static function isStatic(string $path): bool
    {
        return strpbrk($path, self::SPECIAL_CHARS) === false;
    }

    public function __construct()
    {
        $this->lexer = new RegexLexer();
    }

    /**
     * @return array{string, array<int, string>, list<string|TemplateParameter|null>} The key, parameter
     *         names by group number, and the parts of the URL template
     * @throws InvalidArgumentException If the path syntax or a regex is invalid
     */
    public function compile(string $path): array
    {
        $i = $group = 0;
        $params = $template = [];
        $key = $this->parse($path, $i, $group, $params, $template, false);

        return [$key, array_flip($params), $template];
    }

    /**
     * Returns the regex source for bytes [$from, $to) of a key. Both offsets lie between tokens.
     */
    public function regex(string $key, int $from, int $to): string
    {
        $regex = '';
        while ($from < $to) {
            $at = strpos($key, self::MARKER, $from);
            if ($at === false || $at >= $to) {
                return $regex . preg_quote(substr($key, $from, $to - $from), '#');
            }
            $regex .= preg_quote(substr($key, $from, $at - $from), '#') . $this->groups[substr($key, $at, 4)];
            $from = $at + 4;
        }

        return $regex;
    }

    /**
     * Returns the end of the longest common prefix of keys $a and $b, between $from and $length,
     * that routes may share: it ends between tokens and contains no complex group.
     */
    public static function commonPrefix(string $a, string $b, int $from, int $length): int
    {
        // Equal bytes XOR to NUL, so the run of NUL bytes is the common prefix.
        $common = $from + strspn($a ^ $b, "\0", $from, $length - $from);

        $complex = strpos($a, self::MARKER . self::COMPLEX, $from);
        if ($complex !== false && $complex < $common) {
            return $complex;
        }
        // Back off to the start of a placeholder that the prefix would split.
        for ($i = $common - 1; $i >= $from && $i > $common - 4; $i--) {
            if ($a[$i] === self::MARKER) {
                return $i;
            }
        }

        return $common;
    }

    /**
     * @param array<string, int> $params Group number by parameter name
     * @param list<string|TemplateParameter|null> $template Parts of the URL template; null for a raw group
     */
    private function parse(
        string $path,
        int &$i,
        int &$group,
        array &$params,
        array &$template,
        bool $optional
    ): string {
        $key = '';
        $length = strlen($path);

        while ($i < $length) {
            $literalLength = strcspn($path, self::SPECIAL_CHARS, $i);
            if ($literalLength > 0) {
                $literal = substr($path, $i, $literalLength);
                $key .= $literal;
                $template[] = $literal;
                $i += $literalLength;
                continue;
            }

            switch ($path[$i]) {
                case '{':
                    $param = Parameter::read($path, $i, $this->lexer);
                    if (isset($params[$param->name])) {
                        throw new InvalidArgumentException("has a duplicate parameter '{$param->name}'");
                    }
                    $params[$param->name] = ++$group;
                    $group += $param->captures;
                    $pattern = $param->pattern;
                    $key .= $this->placeholder("({$pattern})", $this->kind($pattern, $path, $i));
                    $template[] = $param->template();
                    break;
                case '(':
                    $open = $i;
                    [$raw, $captures] = $this->lexer->read($path, $i, $open);
                    $group += $captures;
                    // A quantifier never ends with ")", and routes never share a quantified group
                    $kind = $raw[-1] === ')' ? $this->kind(substr($raw, 1, -1), $path, $i) : self::COMPLEX;
                    // A group of its own confines inline options to the raw group, even ones the lexer missed
                    $key .= $this->placeholder("(?:{$raw})", $kind);
                    $template[] = null;
                    break;
                case '[':
                    $i++;
                    $template[] = '[';
                    $inner = $this->parse($path, $i, $group, $params, $template, true);
                    $template[] = ']';
                    $key .= $this->placeholder('(?:' . $this->regex($inner, 0, strlen($inner)) . ')?', self::COMPLEX);
                    break;
                case ']':
                    if (!$optional) {
                        throw new InvalidArgumentException("has an unmatched closing bracket at position {$i}");
                    }
                    $i++;
                    return $key;
                default:
                    throw new InvalidArgumentException("has an unmatched '{$path[$i]}' at position {$i}");
            }
        }

        if ($optional) {
            throw new InvalidArgumentException('has an unmatched opening bracket');
        }

        return $key;
    }

    private function placeholder(string $regex, string $kind): string
    {
        $existing = $this->placeholders[$kind . $regex] ?? null;
        if ($existing !== null) {
            return $existing;
        }

        $id = count($this->groups);
        if ($id >= 255 * 255) {
            throw new InvalidArgumentException('exceeds the limit of 65025 distinct regex groups in one router');
        }
        $placeholder = self::MARKER . $kind . pack('C2', intdiv($id, 255) + 1, $id % 255 + 1);
        $this->groups[$placeholder] = $regex;

        return $this->placeholders[$kind . $regex] = $placeholder;
    }

    /**
     * A group consumes exactly one whole segment if its regex cannot match "/" and a separator
     * or the end of the path follows it at $next.
     */
    private function kind(string $pattern, string $path, int $next): string
    {
        return ($path[$next] ?? '/') === '/' && $this->isSegment($pattern) ? self::SEGMENT : self::COMPLEX;
    }

    private function isSegment(string $pattern): bool
    {
        return $this->segments[$pattern]
            ??= $pattern === Parameter::DEFAULT_PATTERN || preg_match(self::SEGMENT_SAFE, $pattern) === 1;
    }
}
