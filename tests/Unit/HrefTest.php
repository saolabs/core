<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Saola\Core\Http\Middleware\Next;
use Saola\Core\Providers\SaolaServiceProvider;
use Saola\Core\Routing\HrefException;
use Saola\Core\Routing\RouteIndex;
use Saola\Core\Support\SPA;
use Saola\Core\System;
use Tests\TestCase;

/**
 * href() (docs/CONTEXT_DOMAINS_AND_HREF_PLAN_2026-11-18.md §2.5, H3): web (any host), admin (any host, /admin),
 * api (spa false, /api) and app (app.test + appdomain.test). Each context has /probe, which answers href() of the
 * query, so every call runs inside a real request matched to that context.
 */
class HrefTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        System::reset();
        SPA::resetRoutes();
        (new SaolaServiceProvider($this->app))->register();
        Route::aliasMiddleware('next', Next::class);
        config(['app.url' => 'http://example.test', 'sao.primary_host' => null]);

        System::context('web', ['as' => 'web', 'prefix' => '/'])->module(['slug' => 'home', 'prefix' => '/'])->controller(HrefProbe::class)
            ->group(function ($m) {
                $m->get('/', 'link')->name('index');
                $m->get('probe', 'link')->name('probe');
                $m->get('items/{id}', 'link')->name('item');
                $m->get('agents', 'link')->name('agents');
            });
        System::context('web')->module(['slug' => 'study', 'prefix' => 'study'])->controller(HrefProbe::class)
            ->group(fn ($m) => $m->get('{slug}', 'link')->name('show'));
        System::context('admin', ['as' => 'admin', 'prefix' => 'admin'])->module(['slug' => 'users', 'prefix' => '/'])->controller(HrefProbe::class)
            ->group(function ($m) {
                $m->get('probe', 'link')->name('probe');
                $m->get('users', 'link')->name('index');
            });
        System::context('api', ['as' => 'api', 'prefix' => 'api', 'spa' => false])->module(['slug' => 'h', 'prefix' => '/'])->controller(HrefProbe::class)
            ->group(fn ($m) => $m->get('ping', 'link')->name('ping'));
        System::context('app', ['as' => 'app', 'prefix' => '/', 'domain' => ['app.test', 'appdomain.test']])
            ->module(['slug' => 'home', 'prefix' => '/'])->controller(HrefProbe::class)
            ->group(function ($m) {
                $m->get('/', 'link')->name('index');
                $m->get('probe', 'link')->name('probe');
                $m->get('items/{id}', 'link')->name('item');
            });
        System::context('app')->module(['slug' => 'study', 'prefix' => 'learn'])->controller(HrefProbe::class)
            ->group(fn ($m) => $m->get('{slug}', 'link')->name('show'));
        System::pushLaravelRoutes();
        Route::getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        System::reset();
        SPA::resetRoutes();
        parent::tearDown();
    }

    /** href() as answered inside a request to $probe (a /probe URL); an HrefException comes back as 'error: …'. */
    private function href(string $probe, string $name, array $params = [], array $options = []): string
    {
        $json = $this->get($probe.'?'.http_build_query(['n' => $name, 'p' => json_encode($params), 'o' => json_encode($options)]))
            ->assertOk()->json();

        return $json['url'] ?? 'error: '.$json['error'];
    }

    public function test_same_context_gives_a_relative_path_by_short_or_full_name(): void
    {
        $this->assertSame('/items/7', $this->href('http://example.test/probe', 'home.item', ['id' => 7]));
        $this->assertSame('/items/7', $this->href('http://example.test/probe', 'web.home.item', ['id' => 7]));
        $this->assertSame('/items/7?q=x', $this->href('http://example.test/probe', 'home.item', ['id' => 7, 'q' => 'x']));
        // The current context wins over a short name that another context also has.
        $this->assertSame('/study/a', $this->href('http://example.test/probe', 'study.show', ['slug' => 'a']));
        $this->assertSame('/learn/a', $this->href('http://app.test/probe', 'study.show', ['slug' => 'a']));
        // A context on a list of hosts: relative, and the host parameter never leaks into the query.
        $this->assertSame('/items/7', $this->href('http://appdomain.test/probe', 'home.item', ['id' => 7]));
    }

    public function test_another_context_gives_an_absolute_url_on_the_right_host(): void
    {
        // Unique short name of another host-less context: the current (unclaimed) host.
        $this->assertSame('http://example.test/admin/users', $this->href('http://example.test/probe', 'users.index'));
        $this->assertSame('http://example.test/api/ping', $this->href('http://example.test/probe', 'api.h.ping'));
        // To a bound context: its canonical (first) host…
        $this->assertSame('http://app.test/items/7', $this->href('http://example.test/probe', 'app.home.item', ['id' => 7]));
        // …or the current host when it is one of its hosts.
        $this->assertSame('http://appdomain.test/items/7', $this->href('http://appdomain.test/probe', 'app.home.item', ['id' => 7], ['absolute' => true]));
        // From a claimed host to a host-less context: the primary host (APP_URL), not the app's host.
        $this->assertSame('http://example.test/agents', $this->href('http://appdomain.test/probe', 'web.home.agents'));
        config(['sao.primary_host' => 'https://www.example.test']);
        $this->assertSame('https://www.example.test/agents', $this->href('http://app.test/probe', 'web.home.agents'));
    }

    public function test_ports_follow_the_request_in_dev(): void
    {
        $this->assertSame('http://example.test:8099/agents', $this->href('http://app.test:8099/probe', 'web.home.agents'));
        $this->assertSame('http://app.test:8099/', $this->href('http://example.test:8099/probe', 'app.home.index'));
        config(['app.url' => 'http://localhost:8010']);
        $this->assertSame('http://localhost:8010/agents', $this->href('http://app.test:8099/probe', 'web.home.agents'));
    }

    public function test_unknown_or_ambiguous_names_fail(): void
    {
        $ambiguous = $this->href('http://example.test/admin/probe', 'study.show', ['slug' => 'a']);
        $this->assertStringStartsWith('error: ', $ambiguous);
        $this->assertStringContainsString('web.study.show', $ambiguous);
        $this->assertStringContainsString('app.study.show', $ambiguous);
        $this->assertStringContainsString('not defined', $this->href('http://example.test/probe', 'nope.index'));
    }

    public function test_without_a_request_only_full_names_or_an_explicit_context(): void
    {
        $this->assertSame('http://example.test/items/7', href('web.home.item', ['id' => 7]));
        $this->assertSame('http://app.test/items/7', href('app.home.item', ['id' => 7]));
        $this->assertSame('http://example.test/admin/users', href('users.index', [], ['context' => 'admin']));
        $this->expectException(HrefException::class);
        href('home.item', ['id' => 7]);
    }

    /** Octane (§3 rule 5): one app instance, alternating hosts, never a URL of the previous request. */
    public function test_alternating_hosts_in_one_app_instance_never_leak(): void
    {
        $index = $this->app->make(RouteIndex::class);
        $rounds = [
            ['http://appdomain.test/probe', '/items/7', 'http://example.test/agents'],
            ['http://example.test/probe', 'http://app.test/items/7', '/agents'],
            ['http://app.test/probe', '/items/7', 'http://example.test/agents'],
        ];
        foreach ([...$rounds, ...array_reverse($rounds), ...$rounds] as [$probe, $app, $web]) {
            $this->assertSame($app, $this->href($probe, 'app.home.item', ['id' => 7]), $probe);
            $this->assertSame($web, $this->href($probe, 'web.home.agents'), $probe);
        }
        $this->assertSame($index, $this->app->make(RouteIndex::class)); // one index, reused by every request
    }
}

class HrefProbe
{
    public function link(Request $request, ...$args)
    {
        try {
            return response()->json(['url' => href(
                (string) $request->query('n', 'web.home.index'),
                (array) json_decode((string) $request->query('p', '[]'), true),
                (array) json_decode((string) $request->query('o', '[]'), true),
            )]);
        } catch (HrefException $e) {
            return response()->json(['error' => $e->getMessage()]);
        }
    }
}
