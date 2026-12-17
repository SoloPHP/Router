# Changelog

## 4.3.0 - 2026-12-17

### Route cache

- `RouteCache` checks the file header before replacing or deleting a file and before including a file that OPcache does not hold yet. An unrecognized header raises `Solo\Router\UnsafeRouteCacheException`, a subclass of `RuntimeException`, and leaves the file in place.
- New exports carry a PHP comment identifying the cache. Version 4.3 reads caches from 4.2 directly and rebuilds older 4.x exports on first use.
- If a cache file exists but cannot be read, `load()` builds the router in memory and leaves the file in place, even when OPcache holds a compiled copy. `save()` and `clear()` report the permissions problem with a `RuntimeException`.
- `load()` avoids redeclaring an already included class when a cache path points to its file. The header check rejects a lone `<` or the beginning of a generic PHP comment.
- Repeated loads in the same request can clone the last checked router while the compiled file has the same absolute path, inode and modification time. Each router creates its own route instances on demand.

Use a dedicated cache path in a trusted directory. On the first load in a request, a script already compiled by OPcache can run without a header check.

## 4.2.0 - 2026-12-16

### URL generation

- Lookarounds and anchors in parameter patterns see the whole path, as they do in `resolve()`. `/article/{id:\d+(?=\.json)}.json` now generates `/article/42.json`; 4.1.0 checked each value alone and rejected it. Each value is checked against its pattern, ignoring lookarounds and anchors, which also decides whether a `/` stays as it is, and the route's own pattern then checks the whole path.
- For a route with lookarounds or anchors, a path that `resolve()` would not give back throws `InvalidArgumentException` instead of being returned: e.g. `/anchored/42` for `/anchored/{id:^\d+$}`, whose anchor can never match there, or `/n/123` for `/n/{a:\d+}{b:\d+$}` with `a = 1` and `b = 23`, which would resolve to `a = 12`.
- The check uses the final path, including the fallback `/` for an empty path. It also catches an omitted optional parameter taking part of another value, even when only the omitted parameter has a lookaround or anchor.
- An empty string fills a nested optional segment and the segments around it: `/files[/index[{suffix:.*}]]` with `suffix = ''` generates `/files/index` instead of `/files`.
- A PCRE failure while checking a value, e.g. on the backtracking limit, throws `RuntimeException`, as `resolve()` does, instead of an `InvalidArgumentException` that says the value does not match.

### Route cache

- The router compiles a URL template for each named route, and `Router::toArray()` and `RouteCache` keep them in format 3. Caches written by 4.0 and 4.1 are rebuilt automatically when first loaded; `fromArray()` rejects their data, as for any incompatible version.
- The cache file is written without indentation or list keys. With the URL templates it is still smaller than before: 250 KB instead of 322 KB for 1,000 named routes.
- A cache file with invalid PHP, e.g. a truncated one, is rebuilt instead of throwing `ParseError`. A write that stores only part of the file throws `RuntimeException` and leaves the previous file in place.
- A relative cache path is included and invalidated in OPcache from the current directory, where it is written, even when `include_path` holds a file with the same name.

### Performance

- `UrlGenerator` parses no route path at run time and creates no `Route` objects. With OPcache and JIT, `generate()` takes 150–400 ns instead of 360–1,500 ns for routes from `/users/{id}` to three parameters, and a request that loads a cached router and generates 20 URLs of distinct routes takes about 7 µs instead of 26 µs.
- Compiling the templates makes `build()` slower with many named routes: 4.0 ms instead of 3.2 ms for 1,000. Without OPcache such a cache file also loads more slowly, in 1.9 ms instead of 1.3 ms; with OPcache, loading still takes about 0.3 µs.

## 4.1.0 - 2026-10-28

### Added

- `UrlGenerator` generates the path of a named route: `(new UrlGenerator($router))->generate('tasks.show', ['id' => 5])` returns `/tasks/5`. It fills in `{name}` and `{name:regex}` parameters and optional segments, encodes values with `rawurlencode()`, keeping `/` where the pattern accepts it, checks each encoded value against its pattern, and appends query values with `http_build_query()`.
- An unknown route name, a missing parameter, a value that does not match its pattern, a parameter the route does not have (query values go in the third argument), and a path with a raw regex group throw `InvalidArgumentException` naming the route and the parameter.
- The generator reads route paths only, so it works with routers restored by `RouteCache` or `Router::fromArray()`. `Router`, the compilers, and the cache format are unchanged: caches written by 4.0 stay valid.

## 4.0.0 - 2026-10-25

### Breaking changes

- Requires PHP 8.3 or later; v3 supported PHP 8.1. Projects on PHP 8.1 or 8.2 can stay on 3.5.
- `RouteCollector` is an independent builder. Call `build()` after configuring routes. It no longer accepts definitions in its constructor.
- `Router` is an immutable runtime with `resolve()`, returning `Matched`, `NotFound`, or `MethodNotAllowed`.
- Registration returns mutable `RouteDefinition` objects. Runtime `Route` objects expose readonly metadata and a full `path`.
- Duplicate paths/names and invalid patterns fail during `build()`.
- The core no longer depends on `solophp/contracts` or implements its v3 interfaces. Integrations must use the new API.
- All registration methods accept opaque `mixed` handlers; dispatch remains an application concern.

### Matching and performance

- Static paths use direct lookup. The dynamic routes of each method compile into one regex shaped as an order-preserving prefix tree, so a lookup is a single `preg_match()` per method. Patterns too large for PCRE are split in order.
- Lookup time no longer grows with the number of routes, including routes that start with a parameter or a regex constraint, such as `/{lang:[a-z]{2}}/…`: about 0.4–0.5 µs instead of 44–167 µs with 1,000 routes. Routes that start with an optional segment are still tried one by one, in 3–7 µs instead of 49–191 µs.
- Misses (404) and 405 checks run one pattern per method instead of scanning candidates.
- `RouteCache` keeps a built router in a PHP file; with OPcache, a request loads it in under 2 µs instead of registering and building the routes. `Router::toArray()` and `Router::fromArray()` export and restore routers for other stores. Runtime `Route` objects are created on first use.
- Static priority, dynamic registration order, explicit HEAD priority, advanced patterns, and raw parameter bytes remain supported.
- PCRE execution failures throw `RuntimeException` rather than appearing as routing misses.

### Validation and fixes

- A route that can never match, because an earlier route with the same method has the same pattern (e.g. `/users/{uid}` after `/users/{id}`), fails during `build()`.
- Regexes in parameters and raw groups are read as PCRE reads them, including `\Q…\E`, character classes, and POSIX classes. Syntax that could affect other routes in the combined pattern is rejected: groups that do not close inside a parameter, backtracking verbs, recursion, subroutine calls, named groups, absolute backreferences (use `\g{-1}`), conditional groups, comments, callouts, `\c`, the `x` option, and raw groups that only set inline options, such as `(?i)` (scope them as `(?i:...)`).
- Whitespace around a parameter name and pattern is ignored, so `{id: \d+}` no longer creates a route that never matches. Empty patterns such as `{id:}` are rejected.
- `#` in a parameter regex no longer breaks the pattern delimiter.
- A string key in the `middlewares` option of `addRoute()` throws, as it already did for `group()`; runtime middleware is always a list.
- Route paths containing NUL bytes are rejected, static paths included.
- Errors in a route path name the route the same way, e.g. `Route 'GET /a{2}' has an invalid parameter name '2'`.

See the [migration guide](https://solophp.github.io/Router/guide/migration-v4) and [performance measurements](https://solophp.github.io/Router/guide/performance). Earlier releases are described in [GitHub Releases](https://github.com/SoloPHP/Router/releases).
