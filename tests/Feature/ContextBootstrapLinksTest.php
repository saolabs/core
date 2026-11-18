<?php

namespace Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Saola\Core\Bootstrap\ContextBootstrap;
use Saola\Core\Engines\ViewContextManager;
use Saola\Core\Http\Middleware\Next;
use Saola\Core\Providers\SaolaServiceProvider;
use Saola\Core\Routing\RouteIndex;
use Saola\Core\Support\SPA;
use Saola\Core\System;
use Tests\TestCase;

/**
 * Links for the client's href() in the bootstrap (docs/CONTEXT_DOMAINS_AND_HREF_PLAN_2026-11-18.md §2.7, H5):
 * a public script never carries a 'self' context (default behind auth) nor an 'ability:…' one.
 */
class ContextBootstrapLinksTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [SaolaServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('sao.bootstrap', ['external' => true, 'contexts' => ['web' => []]]);
        $app['config']->set('sao.i18n.client_scopes.web', ['keys' => ['web'], 'public' => true]);
        $app['config']->set('app.url', 'https://example.test');
    }

    protected function setUp(): void
    {
        parent::setUp();
        System::reset();
        SPA::resetRoutes();
        Route::aliasMiddleware('next', Next::class);
        app(ViewContextManager::class)->registerContext('web', ['base' => 'web']);

        System::context('web', ['as' => 'web', 'prefix' => '/'])->module(['slug' => 'home', 'prefix' => '/'])
            ->group(fn ($m) => $m->get('/', fn () => 'web')->name('index'));
        System::context('admin', ['as' => 'admin', 'prefix' => 'admin', 'middleware' => ['auth']])->module(['slug' => 'users', 'prefix' => '/'])
            ->group(fn ($m) => $m->get('users', fn () => 'admin')->name('index'));
        System::context('partner', ['as' => 'partner', 'prefix' => 'partner', 'links' => 'ability:see-partner'])->module(['slug' => 'deals', 'prefix' => '/'])
            ->group(fn ($m) => $m->get('deals/{id}', fn () => 'partner')->name('show'));
        System::context('app', ['as' => 'app', 'prefix' => '/', 'domain' => ['app.test', 'appdomain.test']])->module(['slug' => 'home', 'prefix' => '/'])
            ->group(fn ($m) => $m->get('/', fn () => 'app')->name('index'));
        System::pushLaravelRoutes();
        Route::getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        System::reset();
        SPA::resetRoutes();
        SPA::inactive();
        parent::tearDown();
    }

    public function test_the_public_script_carries_only_public_links(): void
    {
        $bootstrap = app(ContextBootstrap::class);
        $page = $bootstrap->forPage(request(), 'web');
        $script = $this->get($page['url'])->assertOk()->getContent();
        $this->assertStringContainsString('app.home.index', $script);
        $this->assertStringContainsString('appdomain.test', $script);
        $describe = $bootstrap->describe('web');
        $this->assertSame($page['revision'], $describe['revision']);

        $router = $describe['links']; // spread into payload.router next to `routes`
        $this->assertSame('web', $router['context']);
        $this->assertSame(['app.home.index' => ['app', '/']], $router['links']);
        $this->assertSame(['as' => 'app', 'hosts' => ['app.test', 'appdomain.test']], $router['contexts']['app']);
        $this->assertSame('https://example.test', $router['primary']);
        $this->assertArrayNotHasKey('admin', $router['contexts']);
        $this->assertStringNotContainsString('admin.users', $script);   // 'self' by default behind auth
        $this->assertStringNotContainsString('partner.deals', $script); // ability: never in a public script
        $this->assertSame('web.home.index', $describe['routes'][0]['name']); // the page's own routes, as before
    }

    public function test_ability_links_reach_only_viewers_who_have_it(): void
    {
        Gate::define('see-partner', fn ($user) => $user->id === 1);
        $index = app(RouteIndex::class);

        $this->assertArrayNotHasKey('partner.deals.show', $index->clientLinks('web')['links']);
        $this->assertArrayNotHasKey('partner.deals.show', $index->clientLinks('web', new GenericUser(['id' => 2]))['links']);
        $links = $index->clientLinks('web', new GenericUser(['id' => 1]))['links'];
        $this->assertSame(['partner', '/partner/deals/{id}'], $links['partner.deals.show']);
        $this->assertArrayNotHasKey('admin.users.index', $links);
        // admin's own page links to the public contexts; its own routes are not repeated in links.
        $admin = $index->clientLinks('admin');
        $this->assertArrayHasKey('web.home.index', $admin['links']);
        $this->assertArrayNotHasKey('admin.users.index', $admin['links']);
    }

    public function test_links_are_part_of_the_revision(): void
    {
        $before = app(ContextBootstrap::class)->describe('web')['revision'];
        app()->forgetInstance(RouteIndex::class);
        System::context('blog', ['as' => 'blog', 'prefix' => 'blog'])->module(['slug' => 'posts', 'prefix' => '/'])
            ->group(fn ($m) => $m->get('/', fn () => 'blog')->name('index'));
        System::pushLaravelRoutes(['blog']);
        Route::getRoutes()->refreshNameLookups();

        $this->assertNotSame($before, app(ContextBootstrap::class)->describe('web')['revision']);
    }
}
