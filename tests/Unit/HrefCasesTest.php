<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Saola\Core\Http\Middleware\Next;
use Saola\Core\Providers\SaolaServiceProvider;
use Saola\Core\Routing\HrefException;
use Saola\Core\Routing\RouteIndex;
use Saola\Core\Support\SPA;
use Saola\Core\System;
use Tests\TestCase;

/**
 * tests/fixtures/href-cases.json, the cases the client runs too (tests/routers/href-cases.test.ts there): PHP and JS
 * href() must agree. The world of the fixture is declared through System like an app would; each case runs on a
 * request to from.url whose matched route belongs to from.context.
 */
class HrefCasesTest extends TestCase
{
    private static function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/href-cases.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function cases(): iterable
    {
        foreach (self::fixture()['cases'] as $i => $case) {
            yield "#{$i} {$case['name']} from ".($case['from']['url'] ?? 'no request') => [$case];
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        System::reset();
        SPA::resetRoutes();
        (new SaolaServiceProvider($this->app))->register();
        Route::aliasMiddleware('next', Next::class);

        $world = self::fixture();
        config(['app.url' => $world['primary'], 'sao.primary_host' => null]);
        foreach ($world['contexts'] as $slug => $context) {
            System::context($slug, ['as' => $slug, 'prefix' => '/', 'domain' => $context['hosts'] ?: null, 'spa' => $slug !== 'api']);
            $modules = [];
            foreach ($context['routes'] as $name => $path) {
                [, $module, $route] = explode('.', $name, 3);
                $modules[$module][$route] = $path;
            }
            foreach ($modules as $module => $routes) {
                System::context($slug)->module(['slug' => $module, 'prefix' => '/'])->controller(self::class)
                    ->group(function ($m) use ($routes) {
                        foreach ($routes as $route => $path) {
                            $m->get($path, 'unused')->name($route);
                        }
                    });
            }
        }
        System::pushLaravelRoutes();
        Route::getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        System::reset();
        SPA::resetRoutes();
        parent::tearDown();
    }

    #[DataProvider('cases')]
    public function test_case(array $case): void
    {
        $request = null;
        if ($case['from'] !== null) {
            $request = Request::create($case['from']['url']);
            $first = array_key_first(self::fixture()['contexts'][$case['from']['context']]['routes']);
            $route = Route::getRoutes()->getByName($first);
            $request->setRouteResolver(fn () => $route);
        }

        try {
            $url = $this->app->make(RouteIndex::class)->url($case['name'], $case['params'], $case['options'] ?? [], $request);
        } catch (HrefException $e) {
            $this->assertArrayHasKey('error', $case, $e->getMessage());
            $this->assertStringContainsString($case['error'], $e->getMessage());

            return;
        }
        $this->assertArrayNotHasKey('error', $case, "expected an error, got {$url}");
        $this->assertSame($case['expect'], $url);
    }
}
