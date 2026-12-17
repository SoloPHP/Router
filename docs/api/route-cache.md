# RouteCache

`Solo\Router\RouteCache` keeps a built [Router](/api/router) in a PHP file, so a request loads it from OPcache instead of registering and building routes. See [Route Cache](/features/caching) for usage, deployment, and limitations.

```php
use Solo\Router\RouteCache;

$cache = new RouteCache('/var/www/app/var/cache/routes.php');
```

Use a trusted path dedicated to the cache. `save()` and `clear()` check the file header before replacing or deleting the file, and `load()` before including a file that OPcache does not hold yet. An [unrecognized file](/features/caching#clearing-the-cache) raises `Solo\Router\UnsafeRouteCacheException`, a subclass of `RuntimeException`.

## load()

```php
public function load(callable $define): Router
```

Returns the router stored in the file. If the file is missing, empty or a recognizable but damaged or incompatible cache, `load()` calls `$define` with a new [RouteCollector](/api/route-collector), builds the router, saves it, and returns it. Relative file names are resolved from the current working directory, independently of `include_path`.

If the process lacks read permission on an existing file, `load()` builds the router in memory and leaves the file untouched. Each call rebuilds until the file is readable again. Direct calls to `save()` and `clear()` throw `RuntimeException` in this case.

```php
$router = $cache->load(function (RouteCollector $routes): void {
    $routes->get('/users/{id}', [UserController::class, 'show']);
});
```

Throws:

- `InvalidArgumentException` for invalid definitions, as `build()` does;
- `LogicException` if a handler, middleware, or attribute contains a closure or another object;
- `RuntimeException` if the file cannot be written.

## save()

```php
public function save(Router $router): void
```

Writes the router to the file, replacing it atomically, and invalidates the file in OPcache. Missing directories are created. Throws `LogicException` for routes that cannot be cached and `RuntimeException` if the file cannot be written.

## clear()

```php
public function clear(): void
```

Deletes the file, if it exists, and invalidates it in OPcache, so the next `load()` builds the router again. Throws `RuntimeException` if the file cannot be deleted.
