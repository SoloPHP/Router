<?php

declare(strict_types=1);

namespace Solo\Router;

use InvalidArgumentException;
use RuntimeException;

/**
 * Generates the paths of named routes: the reverse of Router::resolve().
 *
 * It fills in the URL templates that the router compiles for its named routes and keeps in toArray(),
 * so it parses no route path, also with a router restored from RouteCache.
 * The result is a path: a base path or a host is up to the application.
 *
 * @phpstan-import-type UrlTemplate from Router
 */
final readonly class UrlGenerator
{
    public function __construct(private Router $router)
    {
    }

    /**
     * Returns the path of a named route with its parameters filled in, followed by a query string
     * if $query is not empty.
     *
     * Values are encoded with rawurlencode(), and each must then match the pattern of its parameter;
     * a "/" stays as it is where the pattern accepts it, as in {path:.+}. An optional segment is
     * generated only if a parameter in it has a value. A path left empty, as by "[/]", becomes "/".
     *
     * @param array<string, string|int|null> $params Values by parameter name; null counts as no value
     * @param array<mixed> $query Encoded by http_build_query() as RFC 3986 requires
     * @throws InvalidArgumentException If no route has the name, a parameter is missing, unknown or does
     *                                  not match its pattern, or the path has a raw regex group
     * @throws RuntimeException If PCRE fails while checking a value, e.g. on the backtracking limit
     */
    public function generate(string $name, array $params = [], array $query = []): string
    {
        $template = $this->router->getUrlTemplate($name)
            ?? throw new InvalidArgumentException("Route with name '$name' does not exist");

        try {
            $path = self::fill($template, $params);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Cannot generate a URL for route '$name': {$e->getMessage()}", 0, $e);
        } catch (RuntimeException $e) {
            throw new RuntimeException("Cannot generate a URL for route '$name': {$e->getMessage()}", 0, $e);
        }

        if ($path === '') {
            $path = '/';
        }
        if ($query === []) {
            return $path;
        }

        $query = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $query === '' ? $path : "$path?$query";
    }

    /**
     * @param UrlTemplate $template
     * @param array<string, string|int|null> $params
     */
    private static function fill(array $template, array $params): string
    {
        [$parts, $regex, $groups] = $template;
        $path = [];
        $values = []; // Encoded values by name, kept for the route regex
        $contextual = []; // Patterns with lookarounds or anchors and their regexes for a value alone, by name
        $stack = [];
        $missing = null;
        $lastValueIndex = -1;
        foreach ($parts as $part) {
            if (is_array($part)) {
                [$name, $pattern, $isolated, $isContextual] = $part;
                $value = $params[$name] ?? null;
                unset($params[$name]);
                if ($value === null) {
                    $missing ??= $name;
                    continue;
                }

                $lastValueIndex = count($path);
                $path[] = $encoded = self::encode($name, $pattern, $isolated, $isContextual, $value);
                if ($regex !== null) {
                    $values[$name] = $encoded;
                    if ($isContextual) {
                        $contextual[$name] = [$pattern, $isolated];
                    }
                }
            } elseif ($part === '[') {
                $stack[] = [count($path), $missing];
            } elseif ($part === ']') {
                /** @var array{int, ?string} $frame The compiler pairs every "]" with a "[" */
                $frame = array_pop($stack);
                [$start, $previousMissing] = $frame;
                // A nested value also keeps its enclosing segments.
                if ($lastValueIndex < $start) {
                    $path = array_slice($path, 0, $start);
                    $missing = $previousMissing;
                }
            } elseif ($part === null) {
                throw new InvalidArgumentException('its path has a raw regex group, which no parameter can fill');
            } else {
                $path[] = $part;
            }
        }

        if ($missing !== null) {
            throw new InvalidArgumentException("parameter '$missing' is missing");
        }
        if ($params !== []) {
            $unknown = array_key_first($params);
            throw new InvalidArgumentException("it has no parameter '$unknown'; pass query values in \$query");
        }

        $url = implode('', $path);
        return $regex === null || $contextual === [] ? $url : self::verify($url, $regex, $groups, $values, $contextual);
    }

    /**
     * Encodes a value checked alone; a "/" stays literal where the pattern accepts it.
     *
     * @param string|null $isolated The pattern anchored to the value, with its lookarounds and anchors made
     *                              optional; null for the default pattern, which accepts any non-empty value
     * @param bool $contextual Whether the pattern has lookarounds or anchors; the route regex then decides
     */
    private static function encode(
        string $name,
        string $pattern,
        ?string $isolated,
        bool $contextual,
        string|int $value
    ): string {
        $encoded = rawurlencode((string) $value);
        if ($isolated === null) {
            return $encoded === '' ? throw self::mismatch($name, $pattern, '') : $encoded;
        }

        $literal = str_replace('%2F', '/', $encoded);
        $result = preg_match($isolated, $literal);
        if ($result === 1) {
            return $literal;
        }
        if ($result === 0 && $literal !== $encoded) {
            $result = preg_match($isolated, $encoded);
            if ($result === 1) {
                return $encoded;
            }
        }

        if ($result === false) {
            throw self::failed();
        }
        if (!$contextual) {
            throw self::mismatch($name, $pattern, $encoded);
        }

        // Alone the value misses what a lookaround may need around it, e.g. a group of a lookbehind.
        // Its slashes are encoded then, as for the default pattern, and the route regex decides.
        return $encoded;
    }

    /**
     * Lookarounds and anchors are checked once, with the route's own regex, as resolve() matches it,
     * and the route must give every value back.
     *
     * @param array<string, int> $groups Group number by parameter name
     * @param array<string, string> $values Encoded values by parameter name
     * @param non-empty-array<string, array{string, string|null}> $contextual Patterns with lookarounds or
     *                                                             anchors and their regexes for a value alone
     */
    private static function verify(string $url, string $regex, array $groups, array $values, array $contextual): string
    {
        $result = preg_match($regex, $url, $match);
        if ($result !== 1) {
            if ($result === false) {
                throw self::failed();
            }
            // Name the first value that its own pattern rejects, or the only one that the path can reject
            foreach ($contextual as $name => [$pattern, $isolated]) {
                if (count($contextual) === 1 || $isolated !== null && preg_match($isolated, $values[$name]) !== 1) {
                    throw self::mismatch($name, $pattern, $values[$name]);
                }
            }
            $names = implode("', '", array_keys($contextual));
            throw new InvalidArgumentException(
                "its pattern does not match '$url'; check the lookarounds and anchors of '$names'"
            );
        }
        foreach ($values as $name => $value) {
            $resolved = $match[$groups[$name]] ?? '';
            if ($resolved !== $value) {
                $resolved = rawurldecode($resolved);
                throw new InvalidArgumentException("the path '$url' would resolve '$name' to '$resolved'");
            }
        }

        return $url;
    }

    /** A PCRE failure, e.g. on the backtracking limit, must not pass for a value that does not match. */
    private static function failed(): RuntimeException
    {
        return new RuntimeException(preg_last_error_msg());
    }

    private static function mismatch(string $name, string $pattern, string $encoded): InvalidArgumentException
    {
        $value = rawurldecode($encoded);
        return new InvalidArgumentException("parameter '$name' must match '$pattern', got '$value'");
    }
}
