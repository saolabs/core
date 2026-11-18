<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Route;
use Saola\Core\Http\Middleware\Next;
use Saola\Core\Providers\SaolaServiceProvider;
use Saola\Core\Routing\ContextHosts;
use Saola\Core\Support\SPA;
use Saola\Core\System;
use Tests\TestCase;

/**
 * A context bound to hosts (docs/CONTEXT_DOMAINS_AND_HREF_PLAN_2026-11-18.md, H1): one host, a list of hosts, `/` of
 * the bound context winning over the host-less one, controllers untouched by the host parameter.
 */
class ContextDomainRoutesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        System::reset();
        SPA::resetRoutes();
        (new SaolaServiceProvider($this->app))->register();
        Route::aliasMiddleware('next', Next::class);
    }

    protected function tearDown(): void
    {
        System::reset();
        SPA::resetRoutes();
        parent::tearDown();
    }

    /** web (any host) declared first on purpose: pushLaravelRoutes() must still put the bound context in front. */
    private function declare(string|array|null $appDomain): void
    {
        System::context('web', ['as' => 'web', 'slug' => 'web', 'prefix' => '/'])
            ->module(['slug' => 'home', 'prefix' => '/'])->controller(ContextDomainProbe::class)->as('home')
            ->group(function ($m) {
                $m->get('/', 'web')->name('index');
                $m->get('/items/{id}', 'item')->name('item');
            });
        System::context('app', ['as' => 'app', 'slug' => 'app', 'prefix' => '/', 'domain' => $appDomain])
            ->module(['slug' => 'home', 'prefix' => '/'])->controller(ContextDomainProbe::class)->as('home')
            ->group(function ($m) {
                $m->get('/', 'app')->name('index');
                $m->get('/items/{id}', 'item')->name('item');
            });
        System::pushLaravelRoutes();
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_hosts_are_normalized_and_turned_into_a_group_domain(): void
    {
        $this->assertSame(['app.test', 'appdomain.test'], ContextHosts::normalize([' APP.test:8010 ', 'https://appdomain.test/x', '', 'app.test', null]));
        $this->assertSame([], ContextHosts::normalize(null));
        $this->assertSame([null, []], ContextHosts::routeDomain([]));
        $this->assertSame(['app.test', []], ContextHosts::routeDomain(['app.test']));
        $this->assertSame(['{saolaHost}', ['saolaHost' => 'app\.test|appdomain\.test']], ContextHosts::routeDomain(['app.test', 'appdomain.test']));
    }

    public function test_a_context_on_one_host_owns_its_root_there_and_web_keeps_every_other_host(): void
    {
        $this->declare('app.test');

        $this->get('http://app.test/')->assertOk()->assertSeeText('app');
        $this->get('http://example.test/')->assertOk()->assertSeeText('web');
        $this->assertSame('app.test', Route::getRoutes()->getByName('app.home.index')->getDomain());
        $this->assertNull(Route::getRoutes()->getByName('web.home.index')->getDomain());
    }

    public function test_a_context_on_a_list_of_hosts_answers_on_each_and_controllers_get_no_host_argument(): void
    {
        $this->declare(['app.test', 'appdomain.test']);

        $this->get('http://app.test/')->assertSeeText('app');
        $this->get('http://appdomain.test/')->assertSeeText('app');
        $this->get('http://other.test/')->assertSeeText('web');
        // Without ForgetHostParameter the action would receive ['appdomain.test', '7'].
        $this->get('http://appdomain.test/items/7')->assertExactJson(['args' => ['7']]);
        // Registered once: one name, and the route collection still compiles for route:cache.
        $this->assertSame(1, collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => $r->getName() === 'app.home.index')->count());
        $this->assertIsArray(Route::getRoutes()->compile());
    }

    public function test_without_hosts_nothing_changes(): void
    {
        $this->declare(null);

        // No host anywhere: Laravel's own rule as before (the same method + URI registered later replaces the earlier
        // one), the same answer on every host, and no domain on any route.
        $this->assertSame($this->get('http://app.test/')->getContent(), $this->get('http://example.test/')->getContent());
        $this->assertNull(Route::getRoutes()->getByName('app.home.index')->getDomain());
        $this->assertNull(Route::getRoutes()->getByName('app.home.item')->getDomain());
    }

    public function test_two_contexts_cannot_claim_the_same_host(): void
    {
        System::context('web', ['as' => 'web', 'domain' => ['example.test', 'app.test']]);
        System::context('app', ['as' => 'app', 'domain' => 'APP.test']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('app.test');
        System::pushLaravelRoutes();
    }

    public function test_pushing_a_bound_context_after_a_host_less_one_warns(): void
    {
        System::context('web', ['as' => 'web', 'prefix' => '/'])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(fn ($m) => $m->get('/', 'web')->name('i'));
        System::context('app', ['as' => 'app', 'prefix' => '/', 'domain' => 'app.test'])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(fn ($m) => $m->get('/', 'app')->name('i'));

        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings) {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            System::context('web')->pushLaravelRoute();
            System::context('app')->pushLaravelRoute();
        } finally {
            restore_error_handler();
        }
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('«app»', $warnings[0]);
    }

    public function test_a_context_declared_spa_false_is_pushed_outside_the_spa_route_table(): void
    {
        System::context('web', ['as' => 'web', 'prefix' => '/'])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(fn ($m) => $m->get('/', 'web')->name('i'));
        System::context('api', ['as' => 'api', 'prefix' => 'api', 'spa' => false])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(fn ($m) => $m->get('/', 'web')->name('i'));
        SPA::inactive();
        System::pushLaravelRoutes();

        $this->assertNotEmpty(SPA::getRoutes('web'));
        $this->assertEmpty(SPA::getRoutes('api'));
        $this->assertFalse(SPA::isActive()); // the state the caller had is restored
    }

    /**
     * H2: web (no host) with its own pages, a catch-all and the sign-in path; api (no host); app on app.test.
     * $shares and $sharedPaths are what the app declares to let those through on its host.
     */
    private function declareGuarded(array $shares = [], array $sharedPaths = []): void
    {
        config(['sao.host_shared_paths' => $sharedPaths]);
        // api before web: web's catch-all would otherwise swallow /api/* (Laravel matches in registration order).
        System::context('api', ['as' => 'api', 'prefix' => 'api', 'spa' => false])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(fn ($m) => $m->get('ping', 'web')->name('ping'));
        System::context('web', ['as' => 'web', 'prefix' => '/'])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(function ($m) {
                $m->get('agents', 'web')->name('agents');
                $m->get('session-auth/session', 'web')->name('session');
                $m->get('{path}', 'web')->name('spa')->where(['path' => '.*']);
            });
        System::context('app', ['as' => 'app', 'prefix' => '/', 'domain' => 'app.test', 'shares' => $shares])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(fn ($m) => $m->get('/', 'app')->name('i'));
        System::pushLaravelRoutes();
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_routes_of_another_context_do_not_answer_on_a_claimed_host(): void
    {
        $this->declareGuarded();

        $this->get('http://app.test/')->assertOk()->assertSeeText('app');
        $this->get('http://app.test/agents')->assertNotFound();           // a page of web
        $this->get('http://app.test/anything/else')->assertNotFound();    // web's catch-all does not swallow the app host
        $this->get('http://app.test/api/ping')->assertNotFound();         // api is not shared by app
        $this->get('http://example.test/agents')->assertOk()->assertSeeText('web');  // other hosts as before
        $this->get('http://example.test/anything/else')->assertOk();
    }

    public function test_a_claimed_host_lets_through_the_contexts_it_shares_and_the_shared_paths(): void
    {
        $this->declareGuarded(['api'], ['session-auth/*']);

        $this->get('http://app.test/api/ping')->assertOk();
        $this->get('http://app.test/session-auth/session')->assertOk();
        $this->get('http://app.test/agents')->assertNotFound();
    }

    public function test_without_any_host_no_guard_is_added(): void
    {
        System::context('web', ['as' => 'web', 'prefix' => '/'])->module(['slug' => 'h', 'prefix' => '/'])->controller(ContextDomainProbe::class)
            ->group(fn ($m) => $m->get('agents', 'web')->name('agents'));
        System::pushLaravelRoutes();
        Route::getRoutes()->refreshNameLookups();

        $middleware = Route::getRoutes()->getByName('web.h.agents')->gatherMiddleware();
        $this->assertEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_contains($m, 'ContextHost')));
    }
}

class ContextDomainProbe
{
    public function web(): string
    {
        return 'web';
    }

    public function app(): string
    {
        return 'app';
    }

    public function item(...$args)
    {
        return response()->json(['args' => $args]);
    }
}
