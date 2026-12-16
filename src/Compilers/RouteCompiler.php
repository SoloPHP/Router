<?php

declare(strict_types=1);

namespace Solo\Router\Compilers;

use InvalidArgumentException;
use Solo\Router\RouteDefinition;
use Solo\Router\Router;

/**
 * @internal
 * @phpstan-import-type RouteData from Router
 * @phpstan-import-type UrlTemplate from Router
 */
final class RouteCompiler
{
    /** @param list<RouteDefinition> $definitions */
    public function compile(array $definitions): Router
    {
        $compiler = new PatternCompiler();
        $routes = $names = $static = $params = $keys = $patterns = $templates = [];

        foreach ($definitions as $definition) {
            $method = $definition->method->value;
            $path = $definition->fullPath;
            $name = $definition->getName();

            // NUL marks groups in pattern keys; static paths follow the same rule
            if (str_contains($path, PatternCompiler::MARKER)) {
                throw new InvalidArgumentException("Route '$method $path' contains a NUL byte");
            }
            $routeId = count($routes);
            if (PatternCompiler::isStatic($path)) {
                $earlier = $static[$path][$method] ?? null;
                $static[$path][$method] = $routeId;
                $compiled = null;
            } else {
                try {
                    $compiled = $patterns[$path] ??= $compiler->compile($path);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException("Route '$method $path' {$e->getMessage()}", 0, $e);
                }
                [$key, $params[$routeId]] = $compiled;
                $earlier = $keys[$method][$key] ?? null;
                $keys[$method][$key] = $routeId;
            }

            if ($earlier !== null) {
                $previous = $routes[$earlier][1];
                if ($previous === $path) {
                    throw new InvalidArgumentException("Route '$method $path' is already registered");
                }
                throw new InvalidArgumentException(
                    "Route '$method $path' can never match: '$method $previous' has the same pattern"
                );
            }
            if ($name !== null) {
                if (isset($names[$name])) {
                    throw new InvalidArgumentException("Route with name '$name' already exists");
                }
                $names[$name] = $routeId;
                $templates[$name] = $compiled === null
                    ? [[$path], null, []]
                    : $this->urlTemplate($compiler, ...$compiled);
            }

            $routes[] = [
                $method,
                $path,
                $definition->handler,
                $definition->getMiddlewares(),
                $name,
                $definition->getAttributes(),
            ];
        }

        // Release the per-path compilation cache before allocating the prefix trees.
        unset($patterns);
        $dynamic = [];
        foreach ($keys as $method => $methodKeys) {
            $dynamic[$method] = $this->combine($compiler, $methodKeys, $routes);
        }

        return new Router($routes, $names, $static, $dynamic, $params, $templates);
    }

    /**
     * @param string $key The key of the dynamic path
     * @param array<int, string> $names Parameter name by group number
     * @param list<string|Parameter|null> $parts
     * @return UrlTemplate
     */
    private function urlTemplate(PatternCompiler $compiler, string $key, array $names, array $parts): array
    {
        $template = [];
        $contextual = false;
        foreach ($parts as $part) {
            if ($part === null) {
                return [[null], null, []]; // No parameter can fill a raw group
            }
            if ($part instanceof Parameter) {
                $contextual = $contextual || $part->contextual;
                $part = $part->template();
            }
            $template[] = $part;
        }

        // Lookarounds and anchors are checked with the route's own regex, as resolve() matches it
        return $contextual
            ? [$template, '#^' . $compiler->regex($key, 0, strlen($key)) . '$#D', array_flip($names)]
            : [$template, null, []];
    }

    /**
     * Combines the routes of one method into a single pattern, splitting it only when
     * PCRE rejects it, e.g. as too large.
     *
     * @param array<string, int> $keys Route ID by key, in registration order
     * @param list<RouteData> $routes
     * @return list<string>
     * @throws InvalidArgumentException If PCRE rejects the pattern of a single route, e.g. as too large
     */
    private function combine(PatternCompiler $compiler, array $keys, array $routes): array
    {
        $tree = new PrefixTree($compiler);
        foreach ($keys as $key => $routeId) {
            $tree->add((string) $key, $routeId);
        }
        $regex = $tree->regex();
        error_clear_last();
        if (@preg_match($regex, '') !== false) {
            return [$regex];
        }
        if (count($keys) === 1) {
            [$method, $path] = $routes[reset($keys)];
            $reason = error_get_last()['message'] ?? preg_last_error_msg();
            throw new InvalidArgumentException("Route '$method $path' cannot be compiled: $reason");
        }

        $half = intdiv(count($keys), 2);
        unset($tree, $regex);

        return [
            ...$this->combine($compiler, array_slice($keys, 0, $half, true), $routes),
            ...$this->combine($compiler, array_slice($keys, $half, null, true), $routes),
        ];
    }
}
