# Route Cache

Building a router validates every route and compiles its patterns. Without a cache, a PHP-FPM application does this on every request. In the [benchmarks](/guide/performance#building), building the router and resolving one request took 0.1–0.3 ms for 100 routes and 1.3–3.1 ms for 1,000. `RouteCache` keeps the built router in a PHP file that OPcache holds in memory. Loading the warm cache and resolving the same request took about 2 µs.

```php
use Solo\Router\RouteCache;
use Solo\Router\RouteCollector;

$cache = new RouteCache(__DIR__ . '/var/cache/routes.php');

$router = $cache->load(function (RouteCollector $routes): void {
    $routes->get('/users/{id}', [UserController::class, 'show'])->name('users.show');
    $routes->group('/admin', function (RouteCollector $routes): void {
        $routes->get('/dashboard', [AdminController::class, 'dashboard']);
    }, [AuthMiddleware::class]);
});

$result = $router->resolve('GET', '/users/42');
```

`load()` returns the cached router. When the file is missing, it calls the callback with a new collector, builds the router, writes the file, and returns the router. The callback does not run while the cache is used, so keep all route registration inside it.

## Clearing the cache

The file is not compared with your route definitions. Delete it whenever routes change, for example as a deployment step:

```php
(new RouteCache(__DIR__ . '/var/cache/routes.php'))->clear();
```

The next request builds the router and writes the file again. Leave the cache off during development and call `build()` directly, so route changes take effect immediately.

An incompatible Solo Router export is rebuilt automatically. A new cache file starts with a PHP comment identifying it. Earlier 4.x exports are recognized by the `format` and `routes` keys at the start of the returned array.

Use a dedicated path. Before replacing or deleting a file, and before including a file that OPcache does not hold yet, `RouteCache` checks its header. An unrecognized file, such as a PHP file containing route definitions, raises `Solo\Router\UnsafeRouteCacheException` and stays in place. If a damaged cache has lost its header, verify the path and remove the file manually.

Use a trusted directory. On the first load in a request, `load()` uses a readable script in OPcache without reopening the file for a header check. A script compiled by another request can still run if you point the cache at it. If the application has already included the file, `include_once` prevents a second execution until the header is checked.

Each `load()` returns a separate router with its own route instances. Within a request, repeated loads can clone the last router restored from a checked file while OPcache holds the script and the absolute path, inode and modification time match. The clones share the compiled tables. Rewriting a file in place with the same timestamp can leave the previous routes visible for that request. Use `save()` or `clear()` to update the cache. Both check the actual file and discard the remembered router.

If the process cannot read an existing file, `load()` builds the router in memory on every call. `save()` and `clear()` throw `RuntimeException` because they cannot check the file. When warming the cache on deploy, run the command as the PHP worker user or give that user read access to the file.

## What can be cached

Handlers, middleware, and attributes must be plain PHP values: strings, integers, floats, booleans, `null`, arrays, and enums. Closures and other objects cannot be stored in a PHP file, so `load()` and `save()` throw `LogicException` naming the route instead of writing an incomplete cache:

```php
$routes->get('/users', [UserController::class, 'index']);                // Cacheable
$routes->get('/report', 'App\\Report')->middleware('auth');              // Cacheable
$routes->get('/health', fn () => 'ok');                                  // LogicException
$routes->get('/admin', 'admin')->attribute('policy', new AdminPolicy()); // LogicException
```

Reference middleware and handlers by class name or container id, and resolve them in your application.

A route that holds an enum is stored serialized and restored when a request first uses it. The rest of the file stays a constant array, which OPcache shares between requests without building it again.

## Concurrency and OPcache

The file is written to a temporary name and renamed into place, so concurrent requests read either the old file or the complete new one. On a cold cache, several requests may build the router at once; the last write wins, and all of them write the same content.

After writing or clearing the file, `RouteCache` invalidates it in OPcache. This matters in production, where `opcache.validate_timestamps` is often disabled. If `opcache.restrict_api` does not allow the running script to use the OPcache API, `RouteCache` can neither invalidate the file nor see whether OPcache holds it: every load then reads the file header, and with `opcache.validate_timestamps` disabled you have to reset OPcache yourself after clearing the cache.

OPcache does not store a file modified less than `opcache.file_update_protection` seconds ago (2 by default), in case it is still being written. For those first seconds after a write, every request compiles the file again: about 1 ms for 1,000 routes, still less than building the router. To avoid even that, write the cache during deployment, e.g. with `load()` after `clear()`, a few seconds before the application receives traffic.

## Requirements

- Enable OPcache. Without it, PHP parses the cache file on every request, which is still faster than building but much slower than loading it from OPcache.
- Store the file outside the web root, in a directory that only the application can write: `load()` executes it as PHP code.

## Storing the router elsewhere

`Router::toArray()` exports the routing tables as plain PHP values, and `Router::fromArray()` restores them. Use them to keep the router in another store, such as APCu:

```php
use Solo\Router\Router;

$data = apcu_fetch('routes');
if (is_array($data)) {
    $router = Router::fromArray($data);
} else {
    $router = $routes->build();
    apcu_store('routes', $router->toArray());
}
```

The array format is internal and versioned. `fromArray()` throws `InvalidArgumentException` for data exported by an incompatible version.

See the [RouteCache API](/api/route-cache) and [performance measurements](/guide/performance#building).
