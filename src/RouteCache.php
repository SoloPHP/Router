<?php

declare(strict_types=1);

namespace Solo\Router;

use InvalidArgumentException;
use LogicException;
use ParseError;
use RuntimeException;
use Solo\Router\Cache\PhpFile;

use function function_exists;
use function ini_get;
use function is_array;
use function is_file;
use function is_readable;
use function opcache_invalidate;
use function opcache_is_script_cached;
use function str_starts_with;

/**
 * Keeps a built router in a PHP file. With OPcache, loading it costs almost nothing:
 * routes are neither registered nor built again.
 *
 * The file is never compared with the route definitions. Delete it, e.g. with clear(),
 * whenever routes change, and leave the cache off during development.
 */
final readonly class RouteCache
{
    private string $file;

    public function __construct(string $file)
    {
        // Always include the file we write, regardless of include_path.
        $explicit = str_starts_with($file, '/') || preg_match('~^(?:\./|[a-z]:|\\\\|[\w.+-]+://)~i', $file);
        $this->file = $explicit ? $file : './' . $file;
    }

    /**
     * Returns the cached router, or builds one with $define and caches it.
     * If an existing file is unreadable, builds in memory and leaves the file alone.
     *
     * @param callable(RouteCollector): void $define Registers the routes; not called when the cache is used
     * @throws UnsafeRouteCacheException If the file is not a recognized cache
     * @throws LogicException If a route holds a value that cannot be cached, such as a closure
     * @throws RuntimeException If the cache file cannot be written
     */
    public function load(callable $define): Router
    {
        $router = self::read($this->file);
        if ($router !== null) {
            return $router;
        }

        $routes = new RouteCollector();
        $define($routes);
        $router = $routes->build();

        // Registration may have changed the target. Leave unreadable files alone.
        if (!is_file($this->file) || is_readable($this->file)) {
            $this->save($router);
        }

        return $router;
    }

    /**
     * Writes the router to the cache file. Concurrent requests never read a partial file.
     *
     * @throws UnsafeRouteCacheException If the destination is an unrelated file
     * @throws LogicException If a route holds a value that cannot be cached, such as a closure
     * @throws RuntimeException If the cache file cannot be checked or written
     */
    public function save(Router $router): void
    {
        PhpFile::write($this->file, $router);
        $this->invalidate();
    }

    /**
     * Deletes the cache file, so the next load() builds the router again.
     *
     * @throws UnsafeRouteCacheException If the destination is an unrelated file
     * @throws RuntimeException If the cache file cannot be checked or deleted
     */
    public function clear(): void
    {
        PhpFile::delete($this->file);
        $this->invalidate();
    }

    private static function read(string $file): ?Router
    {
        // OPcache can still serve a script after the file disappears or loses read access.
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        try {
            if (self::compiled($file)) {
                // An application class already included in this request must not run twice.
                $data = @include_once $file;
                if ($data !== true) {
                    return is_array($data) ? Router::fromArray($data) : null;
                }

                $previous = PhpFile::previous($file);
                if ($previous !== null) {
                    return $previous;
                }
            }

            // Without OPcache, keeping the router would retain the entire table in PHP memory.
            $router = PhpFile::read($file);
            if ($router !== null && self::compiled($file)) {
                PhpFile::remember($file, $router);
            }

            return $router;
        } catch (ParseError | InvalidArgumentException) {
            return null; // Truncated or written by an incompatible version.
        }
    }

    private static function compiled(string $file): bool
    {
        if (!function_exists('opcache_is_script_cached')) {
            return false;
        }

        return ini_get('opcache.restrict_api')
            ? self::withoutWarnings(static fn(): bool => opcache_is_script_cached($file))
            : opcache_is_script_cached($file);
    }

    private function invalidate(): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        if (ini_get('opcache.restrict_api')) {
            self::withoutWarnings(fn(): bool => opcache_invalidate($this->file, true));
            return;
        }

        opcache_invalidate($this->file, true);
    }

    /**
     * A restricted API emits a warning when the entry script is outside the allowed directory.
     * @param callable(): bool $operation
     */
    private static function withoutWarnings(callable $operation): bool
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
