<?php

declare(strict_types=1);

namespace Solo\Router\Compilers;

use InvalidArgumentException;

/**
 * Splits validated route paths into literals, optional brackets and parameters.
 * Each URL generator owns its templates and the lexer shared by all its paths.
 *
 * @internal
 */
final class UrlTemplate
{
    private readonly RegexLexer $lexer;

    /** @var array<string, list<string|Parameter>> */
    private array $templates = [];

    public function __construct()
    {
        $this->lexer = new RegexLexer();
    }

    /** @return list<string|Parameter> */
    public function forPath(string $path): array
    {
        if (isset($this->templates[$path])) {
            return $this->templates[$path];
        }

        $parts = [];
        $i = $depth = 0;
        $length = strlen($path);
        while ($i < $length) {
            $literal = strcspn($path, PatternCompiler::SPECIAL_CHARS, $i);
            if ($literal > 0) {
                $parts[] = substr($path, $i, $literal);
                $i += $literal;
                continue;
            }

            if ($path[$i] === '{') {
                $parts[] = Parameter::read($path, $i, $this->lexer);
            } elseif ($path[$i] === '(') {
                throw new InvalidArgumentException('its path has a raw regex group, which no parameter can fill');
            } else {
                if ($path[$i] === '[') {
                    $depth++;
                } elseif ($path[$i] === ']' && $depth-- === 0) {
                    throw new InvalidArgumentException("its path has an unmatched closing bracket at position {$i}");
                }
                $parts[] = $path[$i++];
            }
        }
        if ($depth > 0) {
            throw new InvalidArgumentException('its path has an unmatched opening bracket');
        }

        return $this->templates[$path] = $parts;
    }
}
