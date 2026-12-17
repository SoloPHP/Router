<?php

declare(strict_types=1);

namespace Solo\Router\Cache;

use LogicException;
use Solo\Router\Router;
use UnitEnum;

/**
 * Leaves plain route data intact. A route containing an enum needs serialization so
 * the generated file stays a constant array that OPcache can share across requests.
 *
 * @internal
 * @phpstan-import-type RouteData from Router
 */
final class RouteExporter
{
    /**
     * @param list<RouteData|string> $routes
     * @return array<int, RouteData|string> Exported values keyed by their original route IDs.
     */
    public static function export(array $routes): array
    {
        foreach ($routes as $routeId => $route) {
            if (is_string($route)) {
                continue; // Serialized by an earlier export
            }
            [$method, $path, $handler, $middlewares, , $attributes] = $route;
            $hasEnum = false;
            $parts = ['handler' => $handler, 'middleware' => $middlewares, 'attributes' => $attributes];
            foreach ($parts as $part => $value) {
                $type = self::unexportableType($value, $hasEnum);
                if ($type !== null) {
                    throw new LogicException(
                        "Route '$method $path' cannot be exported: its $part contains $type; "
                        . 'only scalars, null, arrays and enums can be exported'
                    );
                }
            }
            if ($hasEnum) {
                $routes[$routeId] = serialize($route);
            }
        }

        return $routes;
    }

    /**
     * Returns the first unsupported type and flags any enums found along the way.
     */
    private static function unexportableType(mixed $value, bool &$hasEnum, int $depth = 0): ?string
    {
        if ($value === null || is_scalar($value)) {
            return null;
        }
        if ($value instanceof UnitEnum) {
            $hasEnum = true;
            return null;
        }
        if (!is_array($value)) {
            return get_debug_type($value);
        }
        if ($depth >= 64) {
            return 'an array nested too deeply';
        }
        foreach ($value as $item) {
            $type = self::unexportableType($item, $hasEnum, $depth + 1);
            if ($type !== null) {
                return $type;
            }
        }

        return null;
    }
}
