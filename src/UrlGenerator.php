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
 * @phpstan-import-type TemplateParameter from Router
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
     *                                  not match its pattern, the path has a raw regex group, or the regex
     *                                  of a route with lookarounds or anchors does not give the values back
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
        $path = '';
        $values = []; // Encoded values by name, kept only when the whole route needs checking
        $stack = [];
        $missing = null;
        $filled = 0;
        foreach ($parts as $part) {
            if (is_array($part)) {
                $name = $part[0];
                $value = $params[$name] ?? null;
                if ($value === null) {
                    unset($params[$name]); // A known null counts as omitted.
                    $missing ??= $name;
                    continue;
                }

                $encoded = self::encode($part, $value);
                $path .= $encoded;
                $filled++;
                if ($regex !== null) {
                    $values[$name] = $encoded;
                }
            } elseif ($part === '[') {
                $stack[] = [strlen($path), $filled, $missing];
            } elseif ($part === ']') {
                /** @var array{int, int, ?string} $frame The compiler pairs every "]" with a "[" */
                $frame = array_pop($stack);
                [$start, $previousFilled, $previousMissing] = $frame;
                // Even an empty value in a nested segment keeps its enclosing segments.
                if ($filled === $previousFilled) {
                    $path = substr($path, 0, $start);
                    $missing = $previousMissing;
                }
            } elseif ($part === null) {
                throw new InvalidArgumentException('its path has a raw regex group, which no parameter can fill');
            } else {
                $path .= $part;
            }
        }

        if ($missing !== null) {
            throw new InvalidArgumentException("parameter '$missing' is missing");
        }
        // Parameter names are unique. Only an extra key requires a search.
        if ($params !== [] && $filled !== count($params)) {
            $unknownNames = array_diff(array_keys($params), array_column($parts, 0));
            $unknown = reset($unknownNames);
            throw new InvalidArgumentException("it has no parameter '$unknown'; pass query values in \$query");
        }

        if ($path === '') {
            $path = '/';
        }
        if ($regex !== null) {
            self::verify($path, $regex, $groups, $values, $parts);
        }

        return $path;
    }

    /** @param TemplateParameter $part */
    private static function encode(array $part, string|int $value): string
    {
        [$name, $pattern, $isolated, $contextual] = $part;
        $encoded = rawurlencode((string) $value);
        if ($isolated === null) {
            return $encoded === '' ? throw self::mismatch($name, $pattern, '') : $encoded;
        }

        $literal = str_replace('%2F', '/', $encoded);
        $result = preg_match($isolated, $literal);
        if ($result === 1) {
            return $literal;
        }
        if ($result === false) {
            throw self::failed();
        }

        // Alone a value may fail where the path passes, e.g. when it repeats a group of an assertion:
        // the route regex decides then
        if ($contextual || ($literal !== $encoded && self::matches($isolated, $encoded))) {
            return $encoded;
        }

        throw self::mismatch($name, $pattern, $encoded);
    }

    private static function matches(string $regex, string $value): bool
    {
        return match (preg_match($regex, $value)) {
            1 => true,
            0 => false,
            false => throw self::failed(),
        };
    }

    /**
     * Checks the final path with the route's own regex, as resolve() does: the regex must match it, give
     * every supplied value back, and capture nothing for an omitted parameter.
     *
     * @param array<string, int> $groups Group number by parameter name
     * @param array<string, string> $values Encoded values by parameter name
     * @param list<string|TemplateParameter|null> $parts
     */
    private static function verify(string $url, string $regex, array $groups, array $values, array $parts): void
    {
        $result = preg_match($regex, $url, $match);
        if ($result === false) {
            throw self::failed();
        }
        if ($result === 0) {
            throw self::pathMismatch($url, $values, $parts);
        }

        $changed = null;
        foreach ($groups as $name => $group) {
            if (($match[$group] ?? '') === ($values[$name] ?? '')) {
                continue;
            }
            // Report a changed input before a capture the caller did not supply.
            $changed = $name;
            if (isset($values[$name])) {
                break;
            }
        }
        if ($changed !== null) {
            $resolved = rawurldecode($match[$groups[$changed]] ?? '');
            throw new InvalidArgumentException("the path '$url' would resolve '$changed' to '$resolved'");
        }
    }

    /**
     * Names the first value that its own pattern rejects, or the only one whose lookarounds or anchors
     * the path can fail.
     *
     * @param array<string, string> $values
     * @param list<string|TemplateParameter|null> $parts
     */
    private static function pathMismatch(string $url, array $values, array $parts): InvalidArgumentException
    {
        $contextual = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            [$name, , , $isContextual] = $part;
            if ($isContextual && isset($values[$name])) {
                $contextual[$name] = $part;
            }
        }

        foreach ($contextual as $name => [, $pattern, $isolated]) {
            if (count($contextual) === 1 || ($isolated !== null && !self::matches($isolated, $values[$name]))) {
                return self::mismatch($name, $pattern, $values[$name]);
            }
        }

        $names = implode("', '", array_keys($contextual));
        $hint = $names === '' ? '' : "; check the lookarounds and anchors of '$names'";
        return new InvalidArgumentException("its pattern does not match '$url'$hint");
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
