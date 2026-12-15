<?php

declare(strict_types=1);

namespace Solo\Router\Compilers;

use InvalidArgumentException;

/**
 * A path parameter, read the same way for matching and URL generation.
 *
 * @internal
 * @phpstan-import-type TemplateParameter from \Solo\Router\Router
 */
final readonly class Parameter
{
    public const string DEFAULT_PATTERN = '[^/]+';

    /**
     * @param string $body The pattern without lookarounds and anchors, which see the rest of the path
     */
    private function __construct(
        public string $name,
        public string $pattern,
        public int $captures,
        private string $body
    ) {
    }

    /** Reads a parameter starting at "{" and advances $i past its closing "}". */
    public static function read(string $path, int &$i, RegexLexer $lexer): self
    {
        $open = $i;
        $end = $i + 1 + strcspn($path, ':}', $i + 1);
        if ($end >= strlen($path)) {
            throw new InvalidArgumentException("has an unmatched '{' at position {$i}");
        }
        $name = trim(substr($path, $i + 1, $end - $i - 1));
        $i = $end + 1;
        if (!preg_match('/^[A-Za-z_]\w*$/D', $name)) {
            throw new InvalidArgumentException("has an invalid parameter name '{$name}'");
        }
        if ($path[$end] === '}') {
            return new self($name, self::DEFAULT_PATTERN, 0, self::DEFAULT_PATTERN);
        }

        [$pattern, $captures, $body] = $lexer->read($path, $i, $open);
        if ($pattern === '') {
            throw new InvalidArgumentException("has an empty pattern for parameter '{$name}'");
        }

        return new self($name, $pattern, $captures, $body);
    }

    /**
     * Describes the parameter for URL generation. A value is checked alone against the pattern
     * without lookarounds and anchors, which also decides whether its slashes stay literal.
     *
     * @return TemplateParameter
     */
    public function template(): array
    {
        if ($this->pattern === self::DEFAULT_PATTERN) {
            return [$this->name, $this->pattern, null, false];
        }

        $contextual = $this->body !== $this->pattern;
        $isolated = "#^(?:{$this->body})$#D";
        // Removing an assertion can leave a regex that does not compile; the route regex then decides alone
        if ($contextual && @preg_match($isolated, '') === false) {
            $isolated = '##';
        }

        return [$this->name, $this->pattern, $isolated, $contextual];
    }
}
