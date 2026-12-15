<?php

declare(strict_types=1);

namespace Solo\Router\Compilers;

use InvalidArgumentException;

/**
 * A path parameter, read the same way for matching and URL generation.
 *
 * @internal
 */
final readonly class Parameter
{
    public const string DEFAULT_PATTERN = '[^/]+';

    /**
     * Anchors, lookarounds and word boundaries, whose match can depend on adjacent values.
     * The ^ in a negated class such as [^/.] is not an anchor.
     */
    private const string CONTEXTUAL = '~(?<!\[)\^|\$|\(\?[=!<]|\\\\[AbBGzZ]~';

    /** Whether the pattern must be checked against the whole path, not the value alone */
    public bool $contextual;

    private function __construct(
        public string $name,
        public string $pattern,
        public int $captures
    ) {
        $this->contextual = $pattern !== self::DEFAULT_PATTERN && preg_match(self::CONTEXTUAL, $pattern) === 1;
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
            return new self($name, self::DEFAULT_PATTERN, 0);
        }

        [$pattern, $captures] = $lexer->read($path, $i, $open);
        if ($pattern === '') {
            throw new InvalidArgumentException("has an empty pattern for parameter '{$name}'");
        }

        return new self($name, $pattern, $captures);
    }
}
