# Performance

Version 4 compiles the dynamic routes of each method into one regular expression shaped as an order-preserving prefix tree. With 1,000 routes, lookups took **0.1–0.6 µs** in every measured layout except optional prefixes (3–6 µs), compared with **4.6–186 µs** in v3.5. Building 1,000 routes and resolving one request took 2.2–2.4 times as long as in v3.5. Loading a warm `RouteCache` and resolving one request took **about 2 µs** for both table sizes. Generating a URL for a named route takes **0.2–0.6 µs**.

These are routing microbenchmarks, **not full-application requests per second**. They include neither HTTP serving nor controller, middleware, database, or network work.

## Lookup with 1,000 routes

Microseconds per lookup, median of seven runs of 10,000 lookups. Each table has 1,000 GET routes: a resource endpoint and the same endpoint with an ID, interleaved. Requests cycle through all routes.

| Layout | Request | v3.5 | v4 | Leaf 5 | Symfony compiled | Slim 4 |
|--------|---------|-----:|---:|-------:|-----------------:|-------:|
| `/resourceN`, `/resourceN/{id}` | static | 0.17 | 0.13 | 0.14 | 0.28 | 0.22 |
| | dynamic | 4.58 | 0.46 | 0.55 | 0.63 | 2.14 |
| | last route | 8.59 | 0.44 | 0.49 | 0.60 | 4.29 |
| | 404 | 16.92 | 0.32 | 0.34 | 0.69 | 7.71 |
| | 405 | 8.66 | 0.43 | — | 4.38 | 2.30 |
| `/api/resourceN/{id}` | dynamic | 4.68 | 0.47 | 18.13 | 0.63 | 2.29 |
| | 404 | 16.97 | 0.33 | 37.17 | 0.71 | 8.73 |
| `/api/{tenant}/resourceN/{id}` | dynamic | 48.24 | 0.56 | — | 0.78 | 6.56 |
| | 404 | 185.69 | 0.39 | — | 0.81 | 27.08 |
| `/{lang:[a-z]{2}}/resourceN/{id}` | dynamic | 44.46 | 0.56 | — | 0.78 | 7.24 |
| | last route | 87.15 | 0.52 | — | 0.69 | 15.83 |
| | 404 | 168.27 | 0.40 | — | 0.80 | 31.05 |
| | 405 | 81.72 | 0.53 | — | 6.91 | 7.75 |
| `[/{lang:[a-z]{2}}]/resourceN/{id}` | dynamic | 48.08 | 3.23 | — | — | — |
| | last route | 94.56 | 6.13 | — | — | — |
| | 404 | 183.56 | 5.74 | — | — | — |
| `/resourceN/{id:\d+}` | dynamic | 4.63 | 0.45 | — | 0.62 | 2.02 |

“Static” requests the resource endpoints; in the tenant and locale layouts they are dynamic too. “404” appends `/missing`; “405” sends POST to GET routes. HEAD requests falling back to GET cost about the same as dynamic hits. A dash means the library does not support that layout or request with the measured API.

## Lookup with 100 routes

| Layout | Request | v3.5 | v4 | Symfony compiled | Slim 4 |
|--------|---------|-----:|---:|-----------------:|-------:|
| `/resourceN/{id}` | dynamic | 0.76 | 0.35 | 0.48 | 0.57 |
| | 404 | 1.85 | 0.20 | 0.56 | 1.05 |
| `/{lang:[a-z]{2}}/resourceN/{id}` | dynamic | 3.38 | 0.37 | 0.53 | 0.79 |
| | 404 | 11.74 | 0.21 | 0.60 | 1.85 |
| `[/{lang:[a-z]{2}}]/resourceN/{id}` | dynamic | 3.60 | 0.53 | — | — |

## Optional segments

Routes share prefixes only where sharing cannot change which route matches first. An optional segment can be present or absent, so backtracking into a shared one could reach a later route before an earlier one. Routes that start with an optional segment are therefore listed one by one inside the pattern. PCRE still rejects them quickly (3–6 µs with 1,000 such routes, against 48–184 µs in v3.5), but lookup time grows with their number. The same applies to parameters whose regex can match `/`, such as `{path:.*}`.

## Building

Milliseconds to register the routes, build the router and resolve one request in a warm process. Each cell is the median of 200 samples for 100 routes or 30 samples for 1,000 routes. “v4 cached” measures loading a warm [RouteCache](/features/caching) file and resolving the same request.

| Layout | Routes | v3.5 | v4 | v4 cached | Leaf 5 | Symfony compiled | Slim 4 |
|--------|-------:|-----:|---:|----------:|-------:|-----------------:|-------:|
| `/resourceN/{id}` | 100 | 0.06 | 0.12 | 0.0014 | 0.11 | 0.62 | 0.18 |
| | 1,000 | 0.59 | 1.28 | 0.0018 | 1.21 | 9.81 | 10.59 |
| `/api/{tenant}/resourceN/{id}` | 100 | 0.11 | 0.22 | 0.0016 | — | 1.03 | 0.14 |
| | 1,000 | 1.07 | 2.52 | 0.0020 | — | 11.28 | 1.48 |
| `/{lang:[a-z]{2}}/resourceN/{id}` | 100 | 0.14 | 0.28 | 0.0016 | — | 1.01 | 0.15 |
| | 1,000 | 1.44 | 3.13 | 0.0019 | — | 11.64 | 1.57 |

The CLI benchmark warms the cache before timing. Subsequent loads in the same process can clone a checked router and share its compiled tables. A warm load and one lookup took 1.4–2.0 µs, compared with 1.5–1.9 µs for version 4.2.0 in the same environment. On the first load of each PHP-FPM request, the router is restored from the tables in OPcache. The clone only helps on subsequent loads within that request.

Building validates every pattern, builds the prefix tree and compiles the URL templates of named routes; PHP caches the compiled regex itself across requests in the same worker. A cached router skips both: OPcache serves the tables from shared memory, and `Route` objects are created only for the routes a request uses. Symfony and Laravel applications normally cache their compiled matchers too; their uncached numbers above are not what they pay in production. Clear the cache whenever routes change.

## URL generation with 1,000 routes

Microseconds per generated URL, median of seven runs of 10,000 URLs. The tables are the lookup tables above with named routes; each request is generated back from its route name and parameters, and every library must return the same path.

| Layout | Request | v4 | Leaf 5 | Symfony compiled | Slim 4 |
|--------|---------|---:|-------:|-----------------:|-------:|
| `/resourceN`, `/resourceN/{id}` | static | 0.18 | 0.06 | 0.79 | 0.40 |
| | dynamic | 0.29 | 0.27 | 1.09 | 0.63 |
| `/api/{tenant}/resourceN/{id}` | static | 0.34 | 0.28 | 1.28 | 0.65 |
| | dynamic | 0.48 | 0.47 | 1.60 | 0.88 |
| `/{lang:[a-z]{2}}/resourceN/{id}` | static | 0.40 | — | 1.29 | 0.72 |
| | dynamic | 0.55 | — | 1.58 | 0.94 |
| `[/{lang:[a-z]{2}}]/resourceN/{id}` | static | 0.46 | — | — | — |
| | dynamic | 0.58 | — | — | — |
| `/resourceN/{id:\d+}` | static | 0.20 | 0.07 | 0.89 | 0.42 |
| | dynamic | 0.43 | 0.31 | 1.40 | 0.71 |

The generators do different work. v4 and Symfony check every value against its pattern. Slim parses the route pattern on every call and checks only that required parameters are present. Leaf replaces the parameters in the registered path without any check, and cannot generate a parameter whose regex contains braces, such as `[a-z]{2}`. v4 compiles the URL templates when it builds the router, so a router loaded from `RouteCache` generates URLs without parsing any route path.

## Measurement method and limits

Measurements were recorded on **16 December 2026**, and the [building](#building) table on **17 December 2026**, with PHP 8.4.21 CLI in an ARM64 Linux container on Apple Silicon. OPcache was enabled and PHP JIT disabled; PCRE 10.44 ran with its JIT; Xdebug was absent.

- Libraries: Solo Router v3.5.0 and this version, Leaf 5.1.1, Symfony Routing 7.4.26 (`CompiledUrlMatcher`, `CompiledUrlGenerator`), and Slim 4.16.1 with FastRoute 1.4.0. v3.5 resolves with `match()` followed by `getAllowedMethods()` on a miss, the work needed to tell 404 from 405.
- All requests were prepared before timing. Every result, including route names and parameters, was checked for every library before the timed runs, which also warmed routes and PCRE caches. The run order of the libraries rotated for lookup and URL generation.
- Leaf was measured only for GET requests in layouts with a literal first segment; Symfony and FastRoute do not support optional segments before other segments.
- This is one machine and a synthetic workload, without confidence intervals or randomized request distributions. Minor differences should not be treated as stable advantages.

The scripts, the full tables for every layout and request type, and the JSON reports are in [`benchmarks/`](https://github.com/SoloPHP/Router/tree/main/benchmarks) in the repository.
