# URL Generation

`UrlGenerator` builds the path of a [named route](/features/named-routes) from parameter values: the reverse of `resolve()`.

```php
use Solo\Router\RouteCollector;
use Solo\Router\UrlGenerator;

$routes = new RouteCollector();
$routes->get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
$routes->get('/tasks/{id:\d+}', [TaskController::class, 'show'])->name('tasks.show');

$router = $routes->build();
$urls = new UrlGenerator($router);

$urls->generate('tasks.show', ['id' => 42]);       // '/tasks/42'
$urls->generate('tasks.index', [], ['page' => 2]); // '/tasks?page=2'
```

Values are strings or integers. The third argument is encoded by `http_build_query()` as RFC 3986 requires, so a space becomes `%20`. The result is a path: prepend a base path or a host in your application if it needs one.

## Encoding and patterns

Values are encoded with `rawurlencode()`, and each encoded value must match the pattern of its parameter:

```php
$routes->get('/users/{name}', [UserController::class, 'show'])->name('users.show');
$routes->get('/files/{path:.+}', [FileController::class, 'show'])->name('files.show');

$urls->generate('users.show', ['name' => 'Jane Doe']);  // '/users/Jane%20Doe'
$urls->generate('users.show', ['name' => 'a/b']);       // '/users/a%2Fb'
$urls->generate('files.show', ['path' => 'docs/a.md']); // '/files/docs/a.md'
$urls->generate('tasks.show', ['id' => 'abc']);         // Throws: must match '\d+'
```

A `/` stays as it is only where the pattern accepts it, as in `{path:.+}`; elsewhere it is encoded as `%2F`. `resolve()` returns parameters as they appear in the path, so decode them with `rawurldecode()` to get the values back.

Lookarounds and anchors see the surrounding path, just as they do in `resolve()`. For example, in `/article/{id:\d+(?=\.json)}.json`, the lookahead can see the `.json` suffix. The value for `id` is just the digits. The generator first makes assertions optional to decide whether to keep literal slashes in each value.

For routes with lookarounds or anchors, the generator then checks the final path against the route's own pattern, even when the parameter containing the assertion was omitted. For example, with `/docs[/{lang:[a-z]{2}(?=/)}]/{slug:.+}`, passing only `slug = en/start` would produce `/docs/en/start`. The route would read `lang = en` and `slug = start`, so `generate()` throws `InvalidArgumentException`.

## Optional segments

An optional segment is generated only if a parameter in it has a value. Its other required parameters must then be supplied. `null` counts as no value. An empty string counts as a value when the pattern accepts it, even in a nested segment.

```php
$routes->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', [ArchiveController::class, 'index'])
    ->name('archive');

$urls->generate('archive');                                    // '/archive'
$urls->generate('archive', ['year' => 2026]);                  // '/archive/2026'
$urls->generate('archive', ['year' => 2026, 'month' => '10']); // '/archive/2026/10'
$urls->generate('archive', ['month' => '10']);                 // Throws: 'year' is missing
```

Optional segments without parameters, such as `[/]` or `[/admin]`, are left out. A path left empty becomes `/`, so a home route under an optional language prefix works without a language:

```php
$routes->group('[/{lang:[a-z]{2}}]', function (RouteCollector $routes) {
    $routes->get('[/]', [HomeController::class, 'index'])->name('home');
});

$urls->generate('home');                   // '/'
$urls->generate('home', ['lang' => 'en']); // '/en'
```

For routes without lookarounds or anchors, the generator checks each value separately. Make sure a parameter cannot consume the separator of an optional segment. For example, `/files/{slug}[.{format}]` generates `/files/report.json` for `slug = report` and `format = json`, but `resolve()` reads the whole `report.json` as the slug. Use `/files/{slug:[^/.]+}[.{format}]` when slugs cannot contain dots.

## Errors

`generate()` throws `InvalidArgumentException` when:

- no route has the name;
- a parameter is missing, or its value does not match its pattern;
- the route has no parameter with a given name: pass query values in the third argument;
- the path contains a raw regex group such as `(admin|user)`, which no value fills: use a parameter such as `{area:admin|user}` instead.

The message names the route and the parameter:

```text
Cannot generate a URL for route 'tasks.show': parameter 'id' must match '\d+', got 'abc'
```

The generator does not check which route a path reaches. If a static route or an earlier route of the same method also matches the path, `resolve()` returns that route, as for any request.

## Cached routers

The router compiles a URL template for each named route when it is built. [RouteCache](/features/caching) and `Router::toArray()` keep the templates, so the generator works the same with a router loaded from a cache and parses no route path at run time:

```php
use Solo\Router\RouteCache;

$router = (new RouteCache(__DIR__ . '/var/cache/routes.php'))->load($defineRoutes);
$urls = new UrlGenerator($router);
```

See the [UrlGenerator API](/api/url-generator).
