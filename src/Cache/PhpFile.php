<?php

declare(strict_types=1);

namespace Solo\Router\Cache;

use RuntimeException;
use Solo\Router\Router;
use Solo\Router\UnsafeRouteCacheException;
use SplFileObject;

use function fileinode;
use function filemtime;
use function is_array;
use function is_file;
use function str_starts_with;

/** @internal On-disk format and safe replacement of the PHP cache file. */
final class PhpFile
{
    private const string HEADER = '<?php /* Solo Router cache */ return ';

    /** @var array{path: string, inode: int, mtime: int, router: Router}|null */
    private static ?array $lastRead = null;

    public static function write(string $path, Router $router): void
    {
        $code = self::HEADER . self::export($router->toArray()) . ";\n";
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create the route cache directory $directory");
        }

        // A file renamed within its directory replaces the old one atomically
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            $written = @file_put_contents($temporary, $code) === strlen($code);
            // Report an unsafe target even if its directory also prevented the temporary write.
            self::checkTarget($path);
            if (!$written || !@rename($temporary, $path)) {
                throw new RuntimeException("Cannot write the route cache file $path");
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public static function delete(string $path): void
    {
        if (self::checkTarget($path) && !@unlink($path)) {
            throw new RuntimeException("Cannot delete the route cache file $path");
        }
    }

    /** Only reuse a checked file. The caller's is_file() populated PHP's stat cache. */
    public static function previous(string $path): ?Router
    {
        $last = self::$lastRead;
        if (
            $last === null || $last['path'] !== $path
            || $last['inode'] !== fileinode($path) || $last['mtime'] !== filemtime($path)
        ) {
            return null;
        }

        return clone $last['router'];
    }

    /** Keep an unused router so every load starts with its own lazy Route instances. */
    public static function remember(string $path, Router $router): void
    {
        if (str_starts_with($path, './') || !is_file($path)) {
            return;
        }
        $inode = fileinode($path);
        $mtime = filemtime($path);
        if ($inode && $mtime !== false) {
            self::$lastRead = ['path' => $path, 'inode' => $inode, 'mtime' => $mtime, 'router' => clone $router];
        }
    }

    public static function read(string $path): ?Router
    {
        if (!self::checkTarget($path)) {
            return null;
        }
        $data = @include $path;

        return is_array($data) ? Router::fromArray($data) : null;
    }

    /** Returns false for a missing file. Rejects other files without executing them. */
    private static function checkTarget(string $path): bool
    {
        self::$lastRead = null;
        if (!is_file($path)) {
            return false;
        }

        try {
            $file = new SplFileObject($path, 'rb');
        } catch (RuntimeException $e) {
            // Another process may have cleared the cache since is_file().
            clearstatcache(true, $path);
            if (!is_file($path)) {
                return false;
            }
            throw new RuntimeException(
                "Cannot verify the route cache file $path. Check read permissions.",
                previous: $e,
            );
        }

        $prefix = $file->fread(128);
        if ($prefix === false) {
            throw new RuntimeException("Cannot read the route cache file $path");
        }
        if (!self::recognizes($prefix, $file->eof())) {
            throw new UnsafeRouteCacheException("Not a Solo Router cache file: $path");
        }

        return true;
    }

    private static function recognizes(string $prefix, bool $complete): bool
    {
        if ($prefix === '' || str_starts_with($prefix, self::HEADER)) {
            return true;
        }

        // Router 4.0 and 4.1 used var_export(), 4.2 used compact arrays.
        $exportStart = '~^<\?php\s+return\s+(?:array\s*\(|\[)\s*["\']format["\']\s*=>\s*-?\d+\s*,\s*';
        if (preg_match($exportStart . '["\']routes["\']\s*=>\s*(?:array\s*\(|\[)~', $prefix) === 1) {
            return true;
        }

        // Only accept a truncated header when we have seen the entire file.
        return $complete && (
            trim($prefix) === '<?php'
            || (str_starts_with($prefix, '<?php /* Solo ') && str_starts_with(self::HEADER, $prefix))
            || preg_match($exportStart . '$~', $prefix) === 1
        );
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
}
