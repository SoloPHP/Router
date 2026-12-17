<?php

declare(strict_types=1);

namespace Solo\Router;

use InvalidArgumentException;
use LogicException;
use ParseError;
use RuntimeException;
use SplFileObject;

/**
 * Keeps a built router in a PHP file. With OPcache, loading it costs almost nothing:
 * routes are neither registered nor built again.
 *
 * The file is never compared with the route definitions. Delete it, e.g. with clear(),
 * whenever routes change, and leave the cache off during development.
 */
final readonly class RouteCache
{
    private const string HEADER = '<?php /* Solo Router cache */ return ';

    /** The path given to include and OPcache: the same file as rename and unlink, regardless of include_path. */
    private string $includePath;

    public function __construct(private string $file)
    {
        $absolute = str_starts_with($file, '/') || preg_match('~^(?:[a-z]:|\\\\|[\w.+-]+://)~i', $file);
        $this->includePath = $absolute ? $file : './' . $file;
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
        if (is_file($this->file) && ($this->compiled() || (is_readable($this->file) && $this->checkTarget()))) {
            $router = $this->read();
            if ($router !== null) {
                return $router;
            }
        }

        $router = self::build($define);
        // A file the process cannot read cannot be checked, so it is left alone
        if (!is_file($this->file) || is_readable($this->file)) {
            $this->save($router);
        }

        return $router;
    }

    /** @param callable(RouteCollector): void $define */
    private static function build(callable $define): Router
    {
        $routes = new RouteCollector();
        $define($routes);

        return $routes->build();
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
        $code = self::HEADER . self::export($router->toArray()) . ";\n";
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create the route cache directory $directory");
        }

        // A file renamed within its directory replaces the old one atomically
        $temporary = $this->file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            $written = @file_put_contents($temporary, $code) === strlen($code);
            // Checked last: registering the routes may have created or replaced the file
            $this->checkTarget();
            if (!$written || !@rename($temporary, $this->file)) {
                throw new RuntimeException("Cannot write the route cache file {$this->file}");
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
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
        if ($this->checkTarget() && !@unlink($this->file)) {
            throw new RuntimeException("Cannot delete the route cache file {$this->file}");
        }
        $this->invalidate();
    }

    /**
     * Whether OPcache already holds the file. load() includes only a file whose header it has
     * checked, so a script in OPcache is either such a file or one the application runs itself.
     * Reading the header on every load would cost more than the include.
     */
    private function compiled(): bool
    {
        return function_exists('opcache_is_script_cached')
            && self::opcache('opcache_is_script_cached', $this->includePath) === true;
    }

    /**
     * Calls the OPcache API. With opcache.restrict_api set, a script outside the allowed path gets
     * a warning on every call, which strict error handlers turn into an exception: mute it there.
     */
    private static function opcache(callable $function, mixed ...$arguments): mixed
    {
        if (!ini_get('opcache.restrict_api')) {
            return $function(...$arguments);
        }

        set_error_handler(static fn(): bool => true);
        try {
            return $function(...$arguments);
        } finally {
            restore_error_handler();
        }
    }

    /** Returns true for an existing cache. Never execute the file to decide whether to replace or delete it. */
    private function checkTarget(): bool
    {
        if (!is_file($this->file)) {
            return false;
        }

        try {
            $file = new SplFileObject($this->file, 'rb');
        } catch (RuntimeException $e) {
            // Another process may have cleared the cache since is_file().
            clearstatcache(true, $this->file);
            if (!is_file($this->file)) {
                return false;
            }
            throw new RuntimeException(
                "Cannot verify the route cache file {$this->file}. Check read permissions.",
                previous: $e,
            );
        }

        $prefix = $file->fread(128);
        if ($prefix === false) {
            throw new RuntimeException("Cannot read the route cache file {$this->file}");
        }
        if ($prefix === '' || str_starts_with($prefix, self::HEADER)) {
            return true;
        }

        // Unmarked exports used var_export() in 4.0/4.1 and compact arrays in 4.2.0.
        // Keep rebuilding truncated caches when their header is still recognizable.
        $exportStart = '~^<\?php\s+return\s+(?:array\s*\(|\[)\s*["\']format["\']\s*=>\s*-?\d+\s*,\s*';
        if (preg_match($exportStart . '["\']routes["\']\s*=>\s*(?:array\s*\(|\[)~', $prefix) === 1) {
            return true;
        }
        $truncated = str_starts_with(self::HEADER, $prefix) || trim($prefix) === '<?php'
            || preg_match($exportStart . '$~', $prefix) === 1;
        if ($file->eof() && $truncated) {
            return true;
        }

        throw new UnsafeRouteCacheException("Not a Solo Router cache file: {$this->file}");
    }

    private function read(): ?Router
    {
        // Included in a scope of its own: the file only returns data. Silenced because
        // clear() in another process may delete the file after is_file().
        try {
            $data = (static fn(string $file): mixed => @include $file)($this->includePath);

            return is_array($data) ? Router::fromArray($data) : null;
        } catch (ParseError | InvalidArgumentException) {
            // Truncated or written by an incompatible version: build again
            return null;
        }
    }

    /**
     * Writes a value as var_export() does, but without indentation and without the keys of lists:
     * the file is a third of the size, so PHP parses it faster when OPcache does not hold it.
     */
    private static function export(mixed $value): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        $list = array_is_list($value);
        $items = [];
        foreach ($value as $key => $item) {
            $items[] = ($list ? '' : var_export($key, true) . '=>') . self::export($item);
        }

        return '[' . implode(',', $items) . ']';
    }

    /** OPcache may not check timestamps in production, so a rewritten file must be invalidated. */
    private function invalidate(): void
    {
        if (function_exists('opcache_invalidate')) {
            self::opcache('opcache_invalidate', $this->includePath, true);
        }
    }
}
