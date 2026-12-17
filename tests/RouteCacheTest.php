<?php

declare(strict_types=1);

namespace Solo\Router\Test;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Solo\Router\Enums\HttpMethod;
use Solo\Router\Results\Matched;
use Solo\Router\Results\MethodNotAllowed;
use Solo\Router\Results\NotFound;
use Solo\Router\RouteCache;
use Solo\Router\RouteCollector;
use Solo\Router\Router;
use Solo\Router\UnsafeRouteCacheException;
use stdClass;

final class RouteCacheTest extends TestCase
{
    private const array URIS = ['', '/', '/en', '/users', '/users/42', '/en/users/me', '/files/a/b', '/admin/reports', '/x'];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/solo-router-cache-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testExportedRouterResolvesExactlyLikeTheBuiltOne(): void
    {
        $built = $this->routes()->build();
        $restored = Router::fromArray($built->toArray());

        $this->assertSameOutcomes($built, $restored);
        $this->assertEquals($built->getRoutes(), $restored->getRoutes());
        $this->assertEquals($built->getRouteByName('users.show'), $restored->getRouteByName('users.show'));
        $this->assertNull($restored->getRouteByName('missing'));
    }

    public function testRestoredRoutesAreCreatedOnceAndShared(): void
    {
        $router = Router::fromArray($this->routes()->build()->toArray());

        $route = $router->getRouteByName('users.show');
        $result = $router->resolve('GET', '/users/42');
        $this->assertInstanceOf(Matched::class, $result);
        $this->assertSame($route, $result->route);
        $this->assertContains($route, $router->getRoutes());
    }

    public function testCacheFileStoresEnumsAndNestedArrays(): void
    {
        $routes = new RouteCollector();
        $routes->get('/report', ['App\Reports', 'show'])
            ->middleware('auth', 'log')
            ->attribute('method', HttpMethod::POST)
            ->attribute('limits', ['burst' => [10, 20], 'ratio' => 0.5, 'strict' => true, 'note' => null]);
        $file = $this->directory . '/routes.php';
        (new RouteCache($file))->save($routes->build());

        // A class constant in the file would keep OPcache from storing the route table as a constant
        $this->assertStringNotContainsString('HttpMethod::POST', (string) file_get_contents($file));
        $loaded = (new RouteCache($file))->load($this->failOnBuild(...));
        foreach ([$loaded, Router::fromArray($loaded->toArray())] as $router) {
            $route = $router->getRoutes()[0];
            $this->assertSame(['App\Reports', 'show'], $route->handler);
            $this->assertSame(['auth', 'log'], $route->middlewares);
            $this->assertSame(HttpMethod::POST, $route->getAttribute('method'));
            $this->assertSame(
                ['burst' => [10, 20], 'ratio' => 0.5, 'strict' => true, 'note' => null],
                $route->getAttribute('limits')
            );
        }
    }

    public function testCacheFileHoldsTheExportedDataExactly(): void
    {
        $routes = $this->routes();
        $routes->get('/report', 'report')
            ->attribute('method', HttpMethod::POST)
            ->attribute('values', [3 => 'three', 'ratio' => 0.1, 'off' => false, 'quote' => "it's a \\ \0 byte"]);
        $router = $routes->build();
        $file = $this->directory . '/routes.php';
        (new RouteCache($file))->save($router);

        $this->assertSame($router->toArray(), require $file);
    }

    public function testOnlyRoutesWithEnumsAreSerialized(): void
    {
        $routes = new RouteCollector();
        $routes->get('/a', 'a')->attribute('method', HttpMethod::POST);
        $routes->get('/b', 'b')->attribute('area', 'admin');
        $routes->get('/c', 'c')->attribute('method', HttpMethod::PUT);
        $exported = $routes->build()->toArray();

        // Serializing costs every request that first uses the route, so plain routes stay arrays
        $this->assertSame(['string', 'array', 'string'], array_map(get_debug_type(...), $exported['routes']));
        $file = $this->directory . '/routes.php';
        (new RouteCache($file))->save(Router::fromArray($exported));
        $this->assertStringNotContainsString('HttpMethod::', (string) file_get_contents($file));
        $restored = (new RouteCache($file))->load($this->failOnBuild(...));
        $this->assertSame(HttpMethod::PUT, $restored->getRoutes()[2]->getAttribute('method'));
    }

    #[DataProvider('unexportableRoutes')]
    public function testValuesThatCannotBeExportedAreRejected(callable $define, string $message): void
    {
        $routes = new RouteCollector();
        $define($routes);
        $router = $routes->build();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $router->toArray();
    }

    public static function unexportableRoutes(): iterable
    {
        yield 'closure handler' => [
            static fn(RouteCollector $r) => $r->get('/a', static fn() => 'a'),
            "Route 'GET /a' cannot be exported: its handler contains Closure; only scalars, null, arrays and enums can be exported",
        ];
        yield 'object in a handler array' => [
            static fn(RouteCollector $r) => $r->post('/b/{id}', [new stdClass(), 'run']),
            "Route 'POST /b/{id}' cannot be exported: its handler contains stdClass",
        ];
        yield 'closure middleware' => [
            static fn(RouteCollector $r) => $r->get('/c', 'c')->middleware('auth', static fn() => null),
            "Route 'GET /c' cannot be exported: its middleware contains Closure",
        ];
        yield 'nested object attribute' => [
            static fn(RouteCollector $r) => $r->get('/d', 'd')->attribute('policy', ['rules' => [new stdClass()]]),
            "Route 'GET /d' cannot be exported: its attributes contains stdClass",
        ];
        yield 'deeply nested attribute' => [
            static fn(RouteCollector $r) => $r->get('/e', 'e')
                ->attribute('tree', array_reduce(range(1, 63), static fn(array $tree): array => [$tree], [])),
            "Route 'GET /e' cannot be exported: its attributes contains an array nested too deeply",
        ];
        yield 'recursive attribute' => [
            static function (RouteCollector $r): void {
                $tree = [];
                $tree[] = &$tree;
                $r->get('/f', 'f')->attribute('tree', $tree);
            },
            "Route 'GET /f' cannot be exported: its attributes contains an array nested too deeply",
        ];
    }

    public function testAttributesNestedUpToTheLimitCanBeExported(): void
    {
        $tree = array_reduce(range(1, 62), static fn(array $tree): array => [$tree], []);
        $routes = new RouteCollector();
        $routes->get('/tree', 'tree')->attribute('tree', $tree);

        $restored = Router::fromArray($routes->build()->toArray());

        $this->assertSame($tree, $restored->getRoutes()[0]->attributes['tree']);
    }

    #[DataProvider('unsupportedData')]
    public function testFromArrayRejectsDataOfOtherVersions(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported router data');

        Router::fromArray($data);
    }

    public static function unsupportedData(): iterable
    {
        $valid = (new RouteCollector())->build()->toArray();

        yield 'empty' => [[]];
        yield 'other format' => [['format' => 0] + $valid];
        yield 'format of 4.0 and 4.1' => [['format' => 2] + $valid];
        yield 'missing URL templates' => [array_diff_key($valid, ['templates' => true])];
        yield 'missing table' => [array_diff_key($valid, ['dynamic' => true])];
        yield 'table of another type' => [['routes' => 'none'] + $valid];
    }

    public function testLoadBuildsOnceAndThenUsesTheFile(): void
    {
        $file = $this->directory . '/routes.php';
        $builds = 0;
        $define = function (RouteCollector $routes) use (&$builds): void {
            $builds++;
            $this->define($routes);
        };

        $first = (new RouteCache($file))->load($define);
        $second = (new RouteCache($file))->load($define);

        $this->assertSame(1, $builds);
        $this->assertFileExists($file);
        $this->assertSameOutcomes($first, $second);
        $this->assertSameOutcomes($this->routes()->build(), $second);
    }

    #[DataProvider('unusableFiles')]
    public function testLoadReplacesAFileItCannotUse(string $contents): void
    {
        $file = $this->directory . '/routes.php';
        file_put_contents($file, $contents);
        $builds = 0;

        $router = (new RouteCache($file))->load(function (RouteCollector $routes) use (&$builds): void {
            $builds++;
            $this->define($routes);
        });

        $this->assertSame(1, $builds);
        $this->assertInstanceOf(Matched::class, $router->resolve('GET', '/users/42'));
        $this->assertInstanceOf(Router::class, (new RouteCache($file))->load($this->failOnBuild(...)));
    }

    public static function unusableFiles(): iterable
    {
        yield 'empty' => [''];
        yield 'indented 4.0 export' => ['<?php return ' . var_export(['format' => 2, 'routes' => []], true) . ';'];
        yield 'compact 4.2.0 export' => ["<?php return ['format'=>3,'routes'=>[]];"];
        yield 'written by another version' => ["<?php return ['format' => 0, 'routes' => []];\n"];
        yield 'returning nothing' => ["<?php\n"];
        yield 'truncated PHP' => ["<?php return ['format' => 2,\n"];
        yield 'truncated header' => ['<?php /* Solo Ro'];
    }

    public static function unrelatedFiles(): iterable
    {
        yield 'PHP script' => ['<?php throw new RuntimeException("This file must not run");'];
        yield 'route definitions' => ['<?php return fn($routes) => $routes->get("/users", "users");'];
        yield 'long preamble' => ['<?php' . str_repeat(' ', 150) . 'return [];'];
        yield 'other versioned data' => ["<?php return ['format' => 2];"];
        yield 'plain text' => ['route definitions'];
        yield 'one byte' => ['<'];
        yield 'start of a PHP comment' => ['<?php /* '];
    }

    #[DataProvider('unrelatedFiles')]
    public function testLoadSaveAndClearRejectOtherFilesWithoutExecutingThem(string $source): void
    {
        $file = $this->directory . '/config.php';
        file_put_contents($file, $source);
        $cache = new RouteCache($file);

        $operations = [
            fn() => $cache->load($this->failOnBuild(...)),
            fn() => $cache->save($this->routes()->build()),
            $cache->clear(...),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('An unrelated file was accepted as a cache');
            } catch (RuntimeException $e) {
                $this->assertInstanceOf(UnsafeRouteCacheException::class, $e);
                $this->assertStringContainsString($file, $e->getMessage());
            }
            $this->assertSame($source, file_get_contents($file));
            $this->assertSame(['config.php'], self::listing($this->directory));
        }
    }

    public function testUnreadableFileIsLeftAloneAndRoutesCanStillBeLoaded(): void
    {
        $file = $this->directory . '/routes.php';
        $source = '<?php return ["format" => 2, "routes" => []];';
        file_put_contents($file, $source);
        chmod($file, 0200);
        if (is_readable($file)) {
            $this->markTestSkipped('Requires a user without permission to read a write-only file');
        }

        $cache = new RouteCache($file);
        $router = $cache->load($this->define(...));
        $this->assertInstanceOf(Matched::class, $router->resolve('GET', '/users/42'));
        foreach ([fn() => $cache->save($router), $cache->clear(...)] as $operation) {
            try {
                $operation();
                $this->fail('Cannot verify an unreadable file');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('read permissions', $e->getMessage());
                $this->assertStringContainsString($file, $e->getMessage());
            }
        }
        chmod($file, 0600);
        $this->assertSame($source, file_get_contents($file));
    }

    public function testSaveChecksTheTargetEvenIfItWasMissingAtLoadTime(): void
    {
        $file = $this->directory . '/routes.php';
        $source = "<?php return ['format' => 1, 'timezone' => 'UTC'];";

        try {
            (new RouteCache($file))->load(static function () use ($file, $source): void {
                file_put_contents($file, $source);
            });
            $this->fail('A file created during registration was overwritten');
        } catch (UnsafeRouteCacheException) {
            $this->assertSame($source, file_get_contents($file));
        }
    }

    public function testSaveReportsAnUnrelatedFileEvenInAReadOnlyDirectory(): void
    {
        $file = $this->directory . '/config.php';
        file_put_contents($file, '<?php return ["timezone" => "UTC"];');
        chmod($this->directory, 0555);
        try {
            if (is_writable($this->directory)) {
                $this->markTestSkipped('Requires a user without permission to write in a read-only directory');
            }
            $this->expectException(UnsafeRouteCacheException::class);
            (new RouteCache($file))->save((new RouteCollector())->build());
        } finally {
            chmod($this->directory, 0755);
        }
    }

    public function testOpcacheServesACheckedCacheWithoutReadingTheFileAgain(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            // Never in OPcache: checked before it could run
            $foreign = "$dir/foreign.php";
            file_put_contents($foreign, '<?php touch(__FILE__ . ".ran"); return fn() => null;');
            try {
                (new RouteCache($foreign))->load($fail);
            } catch (Solo\Router\UnsafeRouteCacheException) {
                echo is_file("$foreign.ran") ? 'foreign ran, ' : 'foreign refused, ';
            }

            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users/{id}', 'users'));
            $cache->load($fail); // checks the header and compiles the file
            echo opcache_is_script_cached($file) ? 'compiled, ' : 'not compiled, ';

            // Same timestamp, so OPcache keeps serving the compiled cache: the file is not read again
            $mtime = filemtime($file);
            file_put_contents($file, '<?php throw new RuntimeException("The file was read again");');
            touch($file, $mtime);
            clearstatcache();
            echo $cache->load($fail)->resolve('GET', '/users/1')->route->handler;
            PHP, ['opcache.validate_timestamps' => 1, 'opcache.revalidate_freq' => 0]);

        $this->assertSame('foreign refused, compiled, users', $output);
    }

    public static function includedClassFiles(): iterable
    {
        yield 'application class' => [<<<'PHP'
            $file = "$dir/controller.php";
            $cache = new RouteCache($file);
            PHP];
        yield 'class replacing a cleared cache' => [<<<'PHP'
            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->save((new RouteCollector())->build());
            $cache->load($fail);
            $cache->clear();
            PHP];
        yield 'class replacing a checked cache by rename' => [<<<'PHP'
            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->save((new RouteCollector())->build());
            $cache->load($fail);
            rename($file, "$file.old");
            opcache_invalidate($file, true);
            PHP];
    }

    #[DataProvider('includedClassFiles')]
    public function testAlreadyLoadedClassInOpcacheCannotBeDeclaredAgain(string $setup): void
    {
        $output = $this->withOpcache($setup . "\n" . <<<'PHP'
            file_put_contents($file, '<?php final class ExampleController {}');
            require $file;
            echo opcache_is_script_cached($file) ? 'compiled, ' : 'not compiled, ';
            try {
                $cache->load($fail);
            } catch (Solo\Router\UnsafeRouteCacheException) {
                echo 'refused';
            }
            PHP);

        $this->assertSame('compiled, refused', $output);
    }

    public function testRewritingInPlaceCannotCauseASecondExecutionOfTheFile(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->load(static fn(RouteCollector $r) => $r->get('/users', 'original'));
            $cache->load($fail);
            $mtime = filemtime($file);

            file_put_contents($file, '<?php final class ReplacementController {}');
            touch($file, $mtime);
            opcache_invalidate($file, true);
            require $file;
            echo opcache_is_script_cached($file) ? 'compiled, ' : 'not compiled, ';

            echo $cache->load($fail)->resolve('GET', '/users')->route->handler;
            try {
                $cache->clear();
            } catch (Solo\Router\UnsafeRouteCacheException) {
                echo ', kept';
            }
            PHP, ['opcache.restrict_api' => $this->directory]);

        $this->assertSame('compiled, original, kept', $output);
    }

    public function testAlternatingCachesStillLoadTheirOwnRouteTables(): void
    {
        $first = new RouteCache($this->directory . '/first.php');
        $second = new RouteCache($this->directory . '/second.php');
        $first->save($this->routes()->build());
        $second->save((new RouteCollector())->build());

        require $this->directory . '/first.php';
        for ($i = 0; $i < 2; $i++) {
            $this->assertInstanceOf(Matched::class, $first->load($this->failOnBuild(...))->resolve('GET', '/users/1'));
            $this->assertSame([], $second->load($this->failOnBuild(...))->getRoutes());
        }
    }

    public function testRepeatedLoadsKeepRuntimeRoutesSeparateAndSeeAnExplicitSave(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'first'));
            $first = $cache->load($fail);
            $route = $first->resolve('GET', '/users')->route;
            $second = (new RouteCache($file))->load($fail);
            $other = $second->resolve('GET', '/users')->route;
            if ($first !== $second && $route !== $other && $route == $other) {
                echo 'independent, ';
            }

            $replacement = new RouteCollector();
            $replacement->get('/users', 'second');
            $cache->save($replacement->build());
            echo $cache->load($fail)->resolve('GET', '/users')->route->handler;
            PHP, ['opcache.validate_timestamps' => 0]);

        $this->assertSame('independent, second', $output);
    }

    public function testCompiledFileReplacedWithADirectoryIsNeverServed(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'stale'));
            opcache_compile_file($file);
            unlink($file);
            mkdir($file);

            try {
                $cache->load(static function (): void {
                    echo 'rebuilt, ';
                });
            } catch (RuntimeException $e) {
                if ($e->getMessage() === "Cannot write the route cache file $file" && is_dir($file)) {
                    echo 'directory kept';
                }
            }
            PHP, ['opcache.validate_timestamps' => 0]);

        $this->assertSame('rebuilt, directory kept', $output);
    }

    public function testOpcacheApiAllowedByRestrictApiInvalidatesARebuiltCache(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'first'));
            $cache->load($fail);

            // A deploy deletes the cache; without timestamp checks only invalidation drops the old script
            unlink($file);
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'second'));
            echo (new RouteCache($file))->load($fail)->resolve('GET', '/users')->route->handler;
            PHP, ['opcache.validate_timestamps' => 0, 'opcache.restrict_api' => $this->directory]);

        $this->assertSame('second', $output);
    }

    public function testRestrictedOpcacheApiRaisesNoWarnings(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            set_error_handler(static function (int $level, string $message): never {
                throw new ErrorException($message, 0, $level);
            });
            $cache = new RouteCache("$dir/cache.php");
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'users'));
            $cache->clear();
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'users'));
            echo $cache->load($fail)->resolve('GET', '/users')->route->handler;
            PHP, ['opcache.restrict_api' => '/nonexistent-' . bin2hex(random_bytes(4))]);

        $this->assertSame('users', $output);
    }

    public function testUnreadableFileHeldByOpcacheIsNotRewritten(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            // OPcache holds an export this version cannot use, and the file has become unreadable
            $file = "$dir/cache.php";
            $source = '<?php /* Solo Router cache */ return ["format" => -1, "routes" => []];';
            file_put_contents($file, $source);
            opcache_compile_file($file);
            chmod($file, 0200);
            if (is_readable($file)) {
                exit('skip');
            }

            $router = (new RouteCache($file))->load(static fn(RouteCollector $routes) => $routes->get('/users', 'built'));
            chmod($file, 0600);
            echo $router->resolve('GET', '/users')->route->handler;
            echo file_get_contents($file) === $source ? ', kept' : ', replaced';
            PHP, ['opcache.validate_timestamps' => 0]);

        $this->assertSame('built, kept', $output);
    }

    public function testEveryLoadBypassesAnUnreadableCompiledCache(): void
    {
        $output = $this->withOpcache(<<<'PHP'
            $file = "$dir/cache.php";
            $cache = new RouteCache($file);
            $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'cached'));
            opcache_compile_file($file);
            chmod($file, 0200);
            if (is_readable($file)) {
                exit('skip');
            }
            echo opcache_is_script_cached($file) ? 'compiled' : 'not compiled';
            for ($i = 0; $i < 2; $i++) {
                $router = $cache->load(static fn(RouteCollector $routes) => $routes->get('/users', 'built'));
                echo ', ', $router->resolve('GET', '/users')->route->handler;
            }
            chmod($file, 0600);
            echo ', ', $cache->load($fail)->resolve('GET', '/users')->route->handler;
            PHP, ['opcache.validate_timestamps' => 0]);

        $this->assertSame('compiled, built, built, cached', $output);
    }

    /**
     * Runs $code in a PHP process with OPcache enabled, which cannot be done at run time.
     * The code sees $dir, the test directory, and $fail, a route definition that must not run.
     *
     * @param array<string, int|string> $ini
     */
    private function withOpcache(string $code, array $ini = []): string
    {
        $script = $this->directory . '/child-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($script, <<<PHP
            <?php
            require \$argv[1];

            use Solo\Router\RouteCache;
            use Solo\Router\RouteCollector;

            if (!extension_loaded('Zend OPcache')) {
                exit('skip');
            }
            \$dir = \$argv[2];
            \$fail = static function (): never {
                throw new RuntimeException('The routes were registered again');
            };

            $code
            PHP);

        // Without file_update_protection, OPcache caches a file the moment it is written
        $options = ['opcache.enable_cli' => 1, 'opcache.file_update_protection' => 0, ...$ini];
        $command = escapeshellarg(PHP_BINARY);
        foreach ($options as $name => $value) {
            $command .= ' -d ' . escapeshellarg("$name=$value");
        }
        $command .= sprintf(
            ' %s %s %s 2>&1',
            escapeshellarg($script),
            escapeshellarg(dirname(__DIR__) . '/vendor/autoload.php'),
            escapeshellarg($this->directory),
        );
        exec($command, $output, $status);
        $output = implode("\n", $output);
        unlink($script);
        if ($output === 'skip') {
            $this->markTestSkipped('Requires the OPcache extension and a user without permission to read a write-only file');
        }
        $this->assertSame(0, $status, $output);

        return $output;
    }

    public function testRelativeCachePathIgnoresFilesOnTheIncludePath(): void
    {
        $cwd = getcwd();
        $includePath = get_include_path();
        mkdir($this->directory . '/other');
        try {
            chdir($this->directory);
            set_include_path($this->directory . '/other');
            (new RouteCache('other/routes.php'))->save((new RouteCollector())->build());
            $cache = new RouteCache('routes.php');
            $cache->save($this->routes()->build());

            $router = $cache->load($this->failOnBuild(...));
            $this->assertInstanceOf(Matched::class, $router->resolve('GET', '/users/42'));

            $cache->save((new RouteCollector())->build());
            $this->assertSame([], $cache->load($this->failOnBuild(...))->getRoutes());
        } finally {
            set_include_path($includePath);
            chdir($cwd);
        }
    }

    public function testSaveCreatesDirectoriesAndLeavesNoTemporaryFiles(): void
    {
        $file = $this->directory . '/var/cache/routes.php';

        (new RouteCache($file))->save($this->routes()->build());

        $this->assertSame(['routes.php'], self::listing(dirname($file)));
    }

    public function testSaveFailsWhenTheDirectoryCannotBeCreated(): void
    {
        file_put_contents($this->directory . '/file', '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot create the route cache directory');

        (new RouteCache($this->directory . '/file/routes.php'))->save($this->routes()->build());
    }

    public function testSaveFailsWhenTheFileCannotBeReplacedAndLeavesNoTemporaryFile(): void
    {
        $file = $this->directory . '/routes.php';
        mkdir($file);

        try {
            (new RouteCache($file))->save($this->routes()->build());
            $this->fail('A directory must not be replaced by the cache file');
        } catch (RuntimeException $e) {
            $this->assertSame("Cannot write the route cache file $file", $e->getMessage());
        }
        $this->assertSame(['routes.php'], self::listing($this->directory));
    }

    public function testRoutesThatCannotBeCachedLeaveNoFile(): void
    {
        $file = $this->directory . '/routes.php';

        try {
            (new RouteCache($file))->load(static fn(RouteCollector $r) => $r->get('/a', static fn() => 'a'));
            $this->fail('A closure handler must not be cached');
        } catch (LogicException) {
        }

        $this->assertFileDoesNotExist($file);
    }

    public function testClearDeletesTheFile(): void
    {
        $file = $this->directory . '/routes.php';
        $cache = new RouteCache($file);
        $cache->save($this->routes()->build());

        $cache->clear();
        $cache->clear();

        $this->assertFileDoesNotExist($file);
    }

    public function testClearFailsWhenTheFileCannotBeDeleted(): void
    {
        stream_wrapper_register('undeletable', UndeletableStream::class);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot delete the route cache file undeletable://routes.php');
            (new RouteCache('undeletable://routes.php'))->clear();
        } finally {
            stream_wrapper_unregister('undeletable');
        }
    }

    /** @return list<string> */
    private static function listing(string $directory): array
    {
        return array_values(array_diff(scandir($directory), ['.', '..']));
    }

    private function routes(): RouteCollector
    {
        $routes = new RouteCollector();
        $this->define($routes);

        return $routes;
    }

    private function define(RouteCollector $routes): void
    {
        $routes->group('[/{lang:[a-z]{2}}]', function (RouteCollector $routes): void {
            $routes->get('[/]', ['App\Home', 'show'])->name('home');
            $routes->get('/users/{id}', ['App\Users', 'show'])->name('users.show')->attribute('permission', 'users');
            $routes->post('/users', ['App\Users', 'store']);
        }, ['locale']);
        $routes->get('/users/me', 'App\Profile')->middleware('auth');
        $routes->head('/users/{id:\d+}', 'App\UsersHead');
        $routes->get('/files/{path:.+}', 'App\Files');
        $routes->group('/admin', function (RouteCollector $routes): void {
            $routes->get('/reports', 'App\Reports');
            $routes->delete('/reports', 'App\Reports');
        }, ['auth', 'admin'], ['area' => 'admin']);
    }

    private function failOnBuild(): never
    {
        $this->fail('The cached router must be used');
    }

    private function assertSameOutcomes(Router $expected, Router $actual): void
    {
        foreach (self::URIS as $uri) {
            $this->assertSame($expected->getAllowedMethods($uri), $actual->getAllowedMethods($uri), $uri);
            foreach (['GET', 'HEAD', 'POST', 'DELETE', 'PATCH'] as $method) {
                $this->assertSame(
                    $this->outcome($expected->resolve($method, $uri)),
                    $this->outcome($actual->resolve($method, $uri)),
                    "$method $uri"
                );
            }
        }
    }

    /** @return list<mixed> */
    private function outcome(Matched|NotFound|MethodNotAllowed $result): array
    {
        return match (true) {
            $result instanceof Matched => [
                $result->route->method,
                $result->route->path,
                $result->route->handler,
                $result->route->middlewares,
                $result->route->name,
                $result->route->attributes,
                $result->params,
            ],
            $result instanceof MethodNotAllowed => ['not allowed', $result->allowedMethods],
            default => ['not found'],
        };
    }
}
