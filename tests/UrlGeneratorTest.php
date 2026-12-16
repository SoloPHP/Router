<?php

declare(strict_types=1);

namespace Solo\Router\Test;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Solo\Router\Enums\HttpMethod;
use Solo\Router\Results\Matched;
use Solo\Router\RouteCache;
use Solo\Router\RouteCollector;
use Solo\Router\Router;
use Solo\Router\UrlGenerator;

final class UrlGeneratorTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/solo-router-urls-' . bin2hex(random_bytes(6)) . '.php';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    #[DataProvider('paths')]
    public function testGeneratedPathResolvesToTheRouteWithTheValues(string $name, array $params, string $path): void
    {
        $values = array_map(strval(...), array_filter($params, static fn(mixed $value): bool => $value !== null));

        foreach ($this->routers() as $source => $router) {
            $this->assertSame($path, (new UrlGenerator($router))->generate($name, $params), $source);

            // resolve() keeps the bytes of the path, so it returns the values encoded
            $result = $router->resolve('GET', $path);
            $this->assertInstanceOf(Matched::class, $result, $source);
            $this->assertSame($name, $result->route->name, $source);
            $this->assertEquals($values, array_map(rawurldecode(...), $result->params), $source);
        }
    }

    public static function paths(): iterable
    {
        yield 'static route' => ['tasks.index', [], '/tasks'];
        yield 'parameter' => ['users.show', ['id' => 'alice'], '/users/alice'];
        yield 'integer value' => ['tasks.show', ['id' => 42], '/tasks/42'];
        yield 'group prefix' => ['admin.users.edit', ['id' => 7], '/admin/users/7/edit'];
        yield 'regex with a brace and a parenthesis' => ['tags.show', ['tag' => 'php'], '/tags/php'];
        yield 'whitespace around the name and the pattern' => ['spaced', ['id' => 3], '/spaced/3'];
        yield 'encoded value' => ['users.show', ['id' => 'a b?c#d%e'], '/users/a%20b%3Fc%23d%25e'];
        yield 'encoded UTF-8' => ['users.show', ['id' => 'café'], '/users/caf%C3%A9'];
        yield 'encoded slash' => ['users.show', ['id' => 'a/b'], '/users/a%2Fb'];
        yield 'slash that the pattern accepts' => ['files', ['path' => 'docs/read me.md'], '/files/docs/read%20me.md'];
        yield 'optional segment left out' => ['archive', [], '/archive'];
        yield 'null leaves an optional segment out' => ['archive', ['year' => null], '/archive'];
        yield 'optional segment' => ['archive', ['year' => 2026], '/archive/2026'];
        yield 'nested optional segment' => ['archive', ['year' => 2026, 'month' => '10'], '/archive/2026/10'];
        yield 'outer optional segment' => ['shop', ['cat' => 'books'], '/shop/category/books'];
        yield 'both optional segments' => [
            'shop',
            ['cat' => 'phones', 'subcat' => 'android'],
            '/shop/category/phones/subcategory/android',
        ];
        yield 'optional segments without parameters left out' => ['reports', [], '/reports'];
        yield 'optional suffix' => ['reports', ['format' => 'json'], '/reports.json'];
        yield 'home route' => ['home', [], '/'];
        yield 'optional prefix' => ['home', ['lang' => 'en'], '/en'];
        yield 'route in a group with an optional prefix' => ['docs', ['lang' => 'uk'], '/uk/docs'];
        yield 'lookbehind and lookahead in the path' => ['article', ['id' => 42], '/article/42.json'];
        yield 'match start at offset zero' => ['start', ['path' => '/start'], '/start'];
        yield 'alternative next to the match start anchor' => ['branch', ['key' => 'ab'], '/branch/ab'];
        yield 'lookahead after an encoded slash' => ['asset', ['file' => 'a/b'], '/asset/a%2Fb.txt'];
        yield 'a literal %2F and a slash' => ['asset', ['file' => 'a%2Fb/c'], '/asset/a%252Fb%2Fc.txt'];
        yield 'lookahead after a literal slash' => ['download', ['file' => 'a/b'], '/download/a/b.txt'];
        yield 'each value decides its own slashes' => ['slashes', ['a' => 'x/y', 'b' => 'p/q'], '/t/x%2Fy/p/q'];
        yield 'quantified lookahead' => ['quantified', ['v' => 'x'], '/q/x/y'];
        yield 'reference to a group in a lookahead' => ['referenced', ['x' => 11], '/r/11'];
        yield 'reference to a group in a lookahead and a slash' => ['referenced', ['x' => 'a/a'], '/r/a%2Fa'];
        yield 'group of a lookbehind that only the path fills' => ['repeated', ['a' => 'x', 'b' => 'xy'], '/lb/x/xy'];
        // Its own pattern cannot check such a value alone, so its slashes are encoded
        yield 'such a value with a slash' => ['repeated', ['a' => 'x', 'b' => 'x/y'], '/lb/x/x%2Fy'];
        yield 'lookbehind sees the final encoding of an earlier value' => [
            'preview',
            ['folder' => 'a/b', 'id' => 42],
            '/preview/a%2Fb/42',
        ];
        yield 'lookahead sees an encoded slash in the next segment' => [
            'pair',
            ['path' => 'dir/a', 'slug' => 'b/c'],
            '/pair/dir/a/b%2Fc',
        ];
        yield 'adjacent simple and complex constraints with a literal suffix' => [
            'product',
            ['lang' => 'en', 'slug' => 'desk', 'id' => 9],
            '/en/desk-9.html',
        ];
        yield 'omitted inner segment keeps the outer value and suffix' => [
            'product',
            ['lang' => 'en', 'slug' => 'desk'],
            '/en/desk.html',
        ];
    }

    #[DataProvider('invalidUrls')]
    public function testInvalidUrlsAreRejected(string $name, array $params, string $message): void
    {
        $generator = new UrlGenerator($this->routes()->build());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $generator->generate($name, $params);
    }

    public static function invalidUrls(): iterable
    {
        yield 'unknown name' => ['tasks.edit', [], "Route with name 'tasks.edit' does not exist"];
        yield 'missing parameter' => [
            'tasks.show',
            [],
            "Cannot generate a URL for route 'tasks.show': parameter 'id' is missing",
        ];
        yield 'null for a required parameter' => ['tasks.show', ['id' => null], "parameter 'id' is missing"];
        yield 'first missing parameter' => ['compare', [], "parameter 'left' is missing"];
        yield 'omitting a segment keeps an earlier missing parameter' => [
            'product',
            ['slug' => null],
            "parameter 'lang' is missing",
        ];
        yield 'value that does not match' => [
            'tasks.show',
            ['id' => 'abc'],
            "Cannot generate a URL for route 'tasks.show': parameter 'id' must match '\\d+', got 'abc'",
        ];
        // The whole value must match, not a part of it
        yield 'value that only starts with a match' => ['tasks.show', ['id' => '5a'], "got '5a'"];
        yield 'value that only ends with a match' => ['tasks.show', ['id' => 'a5'], "got 'a5'"];
        yield 'empty value' => ['users.show', ['id' => ''], "parameter 'id' must match '[^/]+', got ''"];
        yield 'value that matches only one alternative in part' => [
            'reports',
            ['format' => 'jsonp'],
            "parameter 'format' must match 'json|xml', got 'jsonp'",
        ];
        yield 'inner optional segment without the outer one' => [
            'shop',
            ['subcat' => 'android'],
            "parameter 'cat' is missing",
        ];
        yield 'empty value still requires its parent' => ['nested', ['suffix' => ''], "parameter 'id' is missing"];
        yield 'anchor refers to the whole path' => ['anchored', ['id' => 42], "parameter 'id' must match"];
        yield 'match start after a prefix' => ['prefixed', ['id' => 1], "parameter 'id' must match '\G\d+'"];
        yield 'match start cannot bypass an alternative' => ['branch', ['key' => 'b'], "parameter 'key' must match"];
        yield 'assertion must hold at the value boundary' => ['article', ['id' => '42.json'], "parameter 'id' must match"];
        yield 'value checked before the lookarounds' => ['checked', ['a' => 'q', 'b' => 'x'], "parameter 'b' must match"];
        yield 'path that the regex of the route rejects' => ['rootDigits', [], "its pattern does not match '/'"];
        yield 'value that does not repeat the group of a lookbehind' => [
            'repeated',
            ['a' => 'x', 'b' => 'zy'],
            "parameter 'b' must match '(?<=(\w)/)\g{-1}.*', got 'zy'",
        ];
        yield 'value that does not repeat a group of its lookahead' => [
            'referenced',
            ['x' => 'ab'],
            "parameter 'x' must match",
        ];
        yield 'path that resolves to other values' => [
            'ambiguous',
            ['a' => 1, 'b' => 23],
            "the path '/n/123' would resolve 'a' to '12'",
        ];
        yield 'unknown parameter' => [
            'tasks.show',
            ['id' => 5, 'page' => 2],
            "Cannot generate a URL for route 'tasks.show': it has no parameter 'page'; pass query values in \$query",
        ];
        yield 'only known nulls count as omitted' => [
            'archive',
            ['year' => 2026, 'month' => null, 'page' => null, 'sort' => 'new'],
            "it has no parameter 'page'",
        ];
        yield 'parameter of a static route' => ['tasks.index', ['id' => 5], "it has no parameter 'id'"];
        yield 'raw regex group' => [
            'profile',
            [],
            "Cannot generate a URL for route 'profile': its path has a raw regex group, which no parameter can fill",
        ];
    }

    public function testNestedEmptyValueIncludesTheOuterSegment(): void
    {
        $routes = new RouteCollector();
        $routes->get('/files[/index[{suffix:.*}]]', 'files')->name('files');
        $urls = new UrlGenerator($routes->build());

        $this->assertSame('/files/index', $urls->generate('files', ['suffix' => '']));
        $this->assertSame('/files', $urls->generate('files', ['suffix' => null]));
        $this->assertSame('/files/index0', $urls->generate('files', ['suffix' => 0]));
    }

    public function testOmittedSiblingsDoNotContributeMissingParameters(): void
    {
        $routes = new RouteCollector();
        $routes->get('/data[/{group}[/{id}]][.{format}]', 'data')->name('data');
        $urls = new UrlGenerator($routes->build());

        $this->assertSame('/data.json', $urls->generate('data', ['id' => null, 'format' => 'json']));
        $this->assertSame('/data/books/0', $urls->generate('data', ['group' => 'books', 'id' => 0]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("parameter 'group' is missing");
        $urls->generate('data', ['id' => 0, 'format' => 'json']);
    }

    public function testOmittedLanguageCannotConsumePartOfTheSlug(): void
    {
        $routes = new RouteCollector();
        $routes->get('/docs[/{lang:[a-z]{2}(?=/)}]/{slug:.+}', 'docs')->name('docs');
        $router = $routes->build();
        $urls = new UrlGenerator($router);

        $this->assertSame('/docs/guide/start', $urls->generate('docs', ['slug' => 'guide/start']));
        $this->assertSame('/docs/en/start', $urls->generate('docs', ['lang' => 'en', 'slug' => 'start']));
        $this->assertSame(['lang' => 'en', 'slug' => 'start'], $router->resolve('GET', '/docs/en/start')->params);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("the path '/docs/en/start' would resolve 'slug' to 'start'");
        $urls->generate('docs', ['lang' => null, 'slug' => 'en/start']);
    }

    public function testAnOmittedParameterCannotCaptureAnOptionalLiteral(): void
    {
        $routes = new RouteCollector();
        $routes->get('/files[/{lang:[a-z]+(?=/)}][/index{suffix:.*}]/show', 'files')->name('files');
        $urls = new UrlGenerator($routes->build());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("the path '/files/index/show' would resolve 'lang' to 'index'");
        $urls->generate('files', ['suffix' => '']);
    }

    public function testAnEmptyPathIsCheckedAsTheSlashReturnedByGenerate(): void
    {
        $routes = new RouteCollector();
        $routes->get('{empty:^$}', 'empty')->name('empty');
        $urls = new UrlGenerator($routes->build());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("parameter 'empty' must match '^$'");
        $urls->generate('empty', ['empty' => '']);
    }

    public function testTheRootSlashCannotFillAnOmittedParameter(): void
    {
        $routes = new RouteCollector();
        $routes->get('[{path:.+$}]', 'file')->name('file');
        $urls = new UrlGenerator($routes->build());

        $this->assertSame('/', $urls->generate('file', ['path' => '/']));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("the path '/' would resolve 'path' to '/'");
        $urls->generate('file');
    }

    public function testTemplateIsScopedToTheRouteAndKeepsNoParameterValues(): void
    {
        $first = new RouteCollector();
        $first->get('/a[/{id}]', 'a')->name('item');
        $second = new RouteCollector();
        $second->get('/b/{slug}', 'b')->name('item');
        $a = new UrlGenerator($first->build());
        $b = new UrlGenerator($second->build());

        $this->assertSame('/a/1', $a->generate('item', ['id' => 1]));
        $this->assertSame('/b/two', $b->generate('item', ['slug' => 'two']));
        $this->assertSame('/a', $a->generate('item'));
    }

    public function testSharedConstraintKeepsEachRoutesParameterNamesAndOptionalSegments(): void
    {
        $routes = new RouteCollector();
        $routes->get('/users/{ id : [[:digit:]]{2} }', 'user')->name('user');
        $routes->get('/archive[/{page:[[:digit:]]{2}}]', 'archive')->name('archive');
        $router = $routes->build();
        $urls = new UrlGenerator($router);

        $this->assertSame('/users/12', $urls->generate('user', ['id' => 12]));
        $this->assertSame('/archive', $urls->generate('archive'));
        $this->assertSame('/archive/34', $urls->generate('archive', ['page' => 34]));
        $this->assertSame('/users/56', $urls->generate('user', ['id' => 56]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("parameter 'page' must match '[[:digit:]]{2}'");
        $urls->generate('archive', ['page' => 'abc']);
    }

    public function testAssertionCanFollowALongValue(): void
    {
        $routes = new RouteCollector();
        $routes->get('/{prefix}/{id:(?<=/)\d+}', 'item')->name('item');
        $urls = new UrlGenerator($routes->build());
        $prefix = str_repeat('a', 65536);

        $this->assertSame("/$prefix/1", $urls->generate('item', ['prefix' => $prefix, 'id' => 1]));
    }

    public function testMatchStartInsideLookbehindSeesTheStartOfThePath(): void
    {
        $routes = new RouteCollector();
        $routes->get('[/{lang}]/a/{id:(?<=\G/a/)\d+}', 'item')->name('item');
        $router = $routes->build();
        $urls = new UrlGenerator($router);

        $this->assertSame('/a/1', $urls->generate('item', ['id' => 1]));
        $this->assertInstanceOf(Matched::class, $router->resolve('GET', '/a/1'));
        $this->assertSame([], $router->getAllowedMethods('/en/a/1'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("parameter 'id' must match");
        $urls->generate('item', ['lang' => 'en', 'id' => 1]);
    }

    public function testSlashEncodingCanDependOnSeveralFollowingValues(): void
    {
        $routes = new RouteCollector();
        $routes->get('/{a:[^/]+(?=/b%2F2/)}/{b:[^/]+(?=/c%2F3$)}/{c:[^/]+$}', 'chain')->name('chain');
        $router = $routes->build();
        $url = (new UrlGenerator($router))->generate('chain', ['a' => 'a/1', 'b' => 'b/2', 'c' => 'c/3']);

        $this->assertSame('/a%2F1/b%2F2/c%2F3', $url);
        $this->assertInstanceOf(Matched::class, $router->resolve('GET', $url));
    }

    public function testEncodingALaterValueCanInvalidateAnEarlierLookahead(): void
    {
        $routes = new RouteCollector();
        $routes->get('/{a:\d+(?=/b/c$)}/{b:[^/]+$}', 'pair')->name('pair');
        $urls = new UrlGenerator($routes->build());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "its pattern does not match '/1/b%2Fc'; check the lookarounds and anchors of 'a', 'b'"
        );
        $urls->generate('pair', ['a' => 1, 'b' => 'b/c']);
    }

    public function testRegexFailureIsNotReportedAsAnInvalidValue(): void
    {
        $routes = new RouteCollector();
        $routes->get('/v/{value:(a+)+}', 'value')->name('value');
        $urls = new UrlGenerator($routes->build());
        $previousLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage("Cannot generate a URL for route 'value': Backtrack limit exhausted");
            $urls->generate('value', ['value' => str_repeat('a', 64) . '!']);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previousLimit);
        }
    }

    public function testQueryIsEncodedAsRfc3986Requires(): void
    {
        $generator = new UrlGenerator($this->routes()->build());

        $this->assertSame('/tasks', $generator->generate('tasks.index', [], []));
        $this->assertSame('/', $generator->generate('home', [], ['skipped' => null]));
        $this->assertSame(
            '/tasks/5?tab=to%20do&filter%5Bstatus%5D=open',
            $generator->generate('tasks.show', ['id' => 5], [
                'tab' => 'to do',
                'filter' => ['status' => 'open'],
                'skipped' => null,
            ])
        );
    }

    private function routes(): RouteCollector
    {
        $routes = new RouteCollector();
        $routes->get('/tasks', 'tasks.index')->name('tasks.index');
        $routes->get('/tasks/{id:\d+}', 'tasks.show')->name('tasks.show');
        $routes->get('/users/{id}', 'users.show')->name('users.show');
        $routes->group('/admin', function (RouteCollector $routes): void {
            $routes->get('/users/{id:\d+}/edit', 'admin.users.edit')->name('admin.users.edit');
        });
        $routes->get('/tags/{tag:[^/)}]+}', 'tags.show')->name('tags.show');
        $routes->get('/spaced/{ id : \d+ }', 'spaced')->name('spaced');
        $routes->get('/compare/{left}/{right}', 'compare')->name('compare');
        // An enum makes the cache store the route serialized
        $routes->get('/files/{path:.+}', 'files')->name('files')->attribute('method', HttpMethod::GET);
        $routes->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive')->name('archive');
        $routes->get('/shop[/category/{cat}[/subcategory/{subcat}]]', 'shop')->name('shop');
        $routes->get('[/admin]/reports[.{format:json|xml}]', 'reports')->name('reports');
        $routes->group('[/{lang:[a-z]{2}}]', function (RouteCollector $routes): void {
            $routes->get('[/]', 'home')->name('home');
            $routes->get('/docs', 'docs')->name('docs');
        });
        $routes->get('/(admin|user)/profile', 'profile')->name('profile');
        $routes->get('/article/{id:(?<=/article/)\d+(?=\.json)}.json', 'article')->name('article');
        $routes->get('/asset/{file:[^/]+(?=\.txt)}.txt', 'asset')->name('asset');
        $routes->get('/download/{file:.+(?=\.txt)}.txt', 'download')->name('download');
        $routes->get('/preview/{folder:[^/]+(?=/)}/{id:(?<=a%2Fb/)\d+}', 'preview')->name('preview');
        $routes->get('/pair/{path:.+(?=/b%2Fc)}/{slug:[^/.]+$}', 'pair')->name('pair');
        $routes->get('/{lang:[a-z]{2}}[/{slug:[^]}/-]+}[-{id:\d+}]].html', 'product')->name('product');
        $routes->get('/anchored/{id:^\d+$}', 'anchored')->name('anchored');
        $routes->get('/a/{id:\G\d+}', 'prefixed')->name('prefixed');
        $routes->get('{path:\G/start}', 'start')->name('start');
        $routes->get('/branch/{key:(?:\G|a)b}', 'branch')->name('branch');
        $routes->get('/nested[/{id}[{suffix:.*}]]', 'nested')->name('nested');
        $routes->get('/t/{a:[^/]+(?=/)}/{b:.+(?<!/)}', 'slashes')->name('slashes');
        $routes->get('/m/{a:[a-z]+(?=/)}/{b:\d+$}', 'checked')->name('checked');
        $routes->get('/n/{a:\d+}{b:\d+$}', 'ambiguous')->name('ambiguous');
        $routes->get('/q/{v:x(?=/){2}}/y', 'quantified')->name('quantified');
        $routes->get('/r/{x:(?=(.))[^/]+\g{-1}}', 'referenced')->name('referenced');
        $routes->get('[/{x:\d+$}]', 'rootDigits')->name('rootDigits');
        $routes->get('/lb/{a}/{b:(?<=(\w)/)\g{-1}.*}', 'repeated')->name('repeated');

        return $routes;
    }

    /** @return array<string, Router> The same routes built, restored by fromArray() and loaded from a cache file */
    private function routers(): array
    {
        $built = $this->routes()->build();
        $cache = new RouteCache($this->file);
        $cache->save($built);

        return [
            'built' => $built,
            'restored' => Router::fromArray($built->toArray()),
            'cached' => $cache->load(fn() => $this->fail('The cached router must be used')),
        ];
    }
}
