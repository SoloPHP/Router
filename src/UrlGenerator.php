<?php

declare(strict_types=1);

namespace Solo\Router;

use InvalidArgumentException;
use Solo\Router\Compilers\Parameter;
use Solo\Router\Compilers\PatternCompiler;
use Solo\Router\Compilers\UrlTemplate;

/**
 * Generates the paths of named routes: the reverse of Router::resolve().
 *
 * It fills in the path of the route, which every router keeps, including one restored from RouteCache.
 * The result is a path: a base path or a host is up to the application.
 */
final readonly class UrlGenerator
{
    private UrlTemplate $templates;

    public function __construct(private Router $router)
    {
        $this->templates = new UrlTemplate();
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
     */
    public function generate(string $name, array $params = [], array $query = []): string
    {
        $route = $this->router->getRouteByName($name)
            ?? throw new InvalidArgumentException("Route with name '$name' does not exist");

        try {
            $path = $this->path($route, $params);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("Cannot generate a URL for route '$name': {$e->getMessage()}", 0, $e);
        }

        $query = $query === [] ? '' : http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return ($path === '' ? '/' : $path) . ($query === '' ? '' : "?$query");
    }

    /** @param array<string, string|int|null> $params */
    private function path(Route $route, array $params): string
    {
        if ($params === [] && PatternCompiler::isStatic($route->path)) {
            return $route->path;
        }

        $path = '';
        $checks = [];
        /** @var list<array{int, bool, string|null}> $stack Start offset and parent state for each optional segment */
        $stack = [];
        $missing = null;
        $filled = false;
        foreach ($this->templates->forPath($route->path) as $part) {
            if ($part instanceof Parameter) {
                $name = $part->name;
                if (isset($params[$name])) {
                    $path .= $this->encode($part, $params[$name], strlen($path), $checks);
                    $filled = true;
                } else {
                    $missing ??= $name;
                }
                unset($params[$name]);
            } elseif ($part === '[') {
                $stack[] = [strlen($path), $filled, $missing];
                $filled = false;
                $missing = null;
            } elseif ($part === ']') {
                /** @var array{int, bool, string|null} $frame UrlTemplate has matched every "]" with a "[" */
                $frame = array_pop($stack);
                [$start, $parentFilled, $parentMissing] = $frame;
                if (!$filled) {
                    $path = substr($path, 0, $start);
                    $missing = null;
                }
                $filled = $filled || $parentFilled;
                $missing = $parentMissing ?? $missing;
            } else {
                $path .= $part;
            }
        }

        if ($missing !== null) {
            throw new InvalidArgumentException("parameter '$missing' is missing");
        }
        if ($params !== []) {
            $unknown = array_key_first($params);
            throw new InvalidArgumentException("it has no parameter '$unknown'; pass query values in \$query");
        }

        return $checks === [] ? $path : $this->checkAssertions($path, $checks);
    }

    /** @param list<array{Parameter, int, string}> $checks */
    private function encode(Parameter $param, string|int $value, int $start, array &$checks): string
    {
        $encoded = rawurlencode((string) $value);
        $regex = $param->pattern;
        if ($regex === Parameter::DEFAULT_PATTERN && $encoded !== '') {
            return $encoded;
        }

        $literal = str_replace('%2F', '/', $encoded);
        if ($param->contextual) {
            $checks[] = [$param, $start, $literal];
            return $literal;
        }

        $pattern = '#^(?:' . $regex . ')$#D';
        if ($literal !== $encoded && preg_match($pattern, $literal) === 1) {
            return $literal;
        }
        if (preg_match($pattern, $encoded) !== 1) {
            throw $this->mismatch($param, $encoded);
        }

        return $encoded;
    }

    /**
     * A lookaround may depend on a neighbour's slash encoding. Recheck the path
     * after a change. Each parameter can switch from "/" to "%2F" only once.
     *
     * @param list<array{Parameter, int, string}> $checks
     */
    private function checkAssertions(string $path, array $checks): string
    {
        do {
            $shift = 0;
            $failed = null;
            foreach ($checks as $i => [$param, $start, $value]) {
                $start += $shift;
                if (!$this->matchesAt($param->pattern, $path, $start, $value)) {
                    $encoded = str_replace('/', '%2F', $value);
                    $candidate = substr_replace($path, $encoded, $start, strlen($value));
                    if ($value !== $encoded && $this->matchesAt($param->pattern, $candidate, $start, $encoded)) {
                        $path = $candidate;
                        $shift += strlen($encoded) - strlen($value);
                        $value = $encoded;
                    } else {
                        $failed ??= [$param, $value];
                    }
                }
                $checks[$i] = [$param, $start, $value];
            }
        } while ($shift > 0);

        if ($failed !== null) {
            throw $this->mismatch(...$failed);
        }

        return $path;
    }

    /**
     * The offset pins the value to $start while "^" and lookbehinds still see the whole path,
     * so the pattern depends only on the length of the rest of the path.
     */
    private function matchesAt(string $regex, string $path, int $start, string $value): bool
    {
        $after = self::skip(strlen($path) - $start - strlen($value));
        if (str_contains($regex, '\G')) {
            // \G must mean the start of the path, as it does in resolve(), not the offset
            return preg_match('#^' . self::skip($start) . "(?:{$regex}){$after}$#D", $path) === 1;
        }

        return preg_match("#\\G(?:{$regex}){$after}$#D", $path, $match, 0, $start) === 1;
    }

    /** Match an exact byte count without embedding user input in the regex. PCRE caps each repeat at 65535. */
    private static function skip(int $length): string
    {
        return '(?s:' . str_repeat('.{65535}', intdiv($length, 65535)) . '.{' . ($length % 65535) . '})';
    }

    private function mismatch(Parameter $param, string $encoded): InvalidArgumentException
    {
        $value = rawurldecode($encoded);
        return new InvalidArgumentException("parameter '{$param->name}' must match '{$param->pattern}', got '$value'");
    }
}
