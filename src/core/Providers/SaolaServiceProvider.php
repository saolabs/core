<?php
namespace Saola\Core\Providers;

use Illuminate\Support\ServiceProvider;
use Saola\Core\Bootstrap\ContextBootstrapServiceProvider;
use Saola\Core\Http\Middleware\ApplyTheme;
use Saola\Core\Services\ThemeService;
use Saola\Core\View\Finders\ThemeAwareViewFinder;
use Saola\Core\Engines\ViewContextManager;
use Saola\Core\Engines\ViewContextRegistry;
use Saola\Core\View\Services\ViewHelperService;
use Saola\Core\View\Services\ViewStorageManager;

class SaolaServiceProvider extends ServiceProvider
{
    protected const CONFIG_NAMESPACES = ['sao', 'saola'];

    /**
     * Đăng ký service, helper và repository nếu môi trường cho phép.
     */
    public function register()
    {
        if (!$this->app) {
            return;
        }

        $this->registerConfigAliases();
        $this->mergeConfigFrom(__DIR__.'/../../config/contexts.php', 'saola-contexts');
        $this->app->register(LanguageServiceProvider::class);
        // A plain context must render compiled .sao views with core alone.
        // Laravel deduplicates this if an existing host registers it explicitly.
        $this->app->register(BladeDirectiveServiceProvider::class);

        // Registry chứa cấu hình ổn định của worker; manager chứa lựa chọn view
        // theo request nên phải là scoped để an toàn với Octane.
        $this->app->singleton(ViewContextRegistry::class, function () {
            return new ViewContextRegistry();
        });

        $this->app->scoped(ViewContextManager::class, function ($app) {
            return new ViewContextManager($app->make(ViewContextRegistry::class));
        });

        $this->app->scoped(ViewStorageManager::class, function ($app) {
            return new ViewStorageManager();
        });

        $this->app->scoped(ViewHelperService::class, function ($app) {
            return new ViewHelperService(
                $app->make(ViewStorageManager::class),
                $app->make(ViewContextManager::class),
            );
        });

        // Không giữ trạng thái theo request (slug luôn đọc lại từ cache), nên
        // singleton là đúng — xem ghi chú đầu ThemeService.
        $this->app->singleton(ThemeService::class);

        // Bảng tên route → context, dựng một lần sau khi đẩy route, chỉ đọc (Octane: không mang dữ liệu request).
        $this->app->singleton(\Saola\Core\Routing\RouteIndex::class);

        // Callback Saola::share đăng ký lúc boot phải sống qua mọi request.
        $this->app->singleton(\Saola\Core\Services\ClientShare::class);
        $this->app->scoped(\Saola\Core\Services\ClientAuth::class);
        $this->app->make(\Saola\Core\Services\ClientShare::class)->share('auth',
            fn ($request) => app(\Saola\Core\Services\ClientAuth::class)->export($request));
        $this->app->register(AuthServiceProvider::class);
        // installed.json chỉ đổi khi composer chạy: đọc một lần mỗi worker.
        $this->app->singleton(\Saola\Core\Services\PackageAssets::class);

        // Thay finder mặc định bằng bản biết rơi từ theme về base gốc. Phải
        // `extend` chứ không `singleton` mới, để giữ nguyên hints/extensions mà
        // Laravel và các package khác đã nạp vào finder gốc.
        $this->app->extend('view.finder', function ($finder, $app) {
            if ($finder instanceof ThemeAwareViewFinder) {
                return $finder;
            }
            $themed = new ThemeAwareViewFinder(
                $app['files'],
                $finder->getPaths(),
                $finder->getExtensions(),
            );
            foreach ($finder->getHints() as $namespace => $paths) {
                $themed->addNamespace($namespace, $paths);
            }

            return $themed;
        });

        $this->app->register(ViewContextServiceProvider::class);
        $this->app->register(ContextBootstrapServiceProvider::class);

        // Đăng ký OctaneServiceProvider nếu Laravel Octane được phát hiện
        // Nếu project có cài Laravel Octane thì tự động đăng ký provider OctaneServiceProvider để hỗ trợ Octane.
        if (class_exists('Laravel\Octane\Octane')) {
            $this->app->register(OctaneServiceProvider::class);
        }

        // Bind repository vào container (nếu Laravel đang chạy)
        if ($this->app->bound('config')) {
            // $this->app->bind(
            //     \Saola\Core\Contracts\UserRepositoryInterface::class,
            //     \Saola\Core\epositories\UserRepository::class
            // );
        }
    }

    /**
        * Boot các thành phần của Saola.
     */
    public function boot()
    {
        if (!$this->app) {
            return;
        }

        // Đẩy thẳng vào nhóm `web` thay vì cấp một alias: alias thì route nào
        // quên gắn là render sai theme mà không lỗi gì.
        if ($this->app->bound('router')) {
            $this->app['router']->pushMiddlewareToGroup('web', ApplyTheme::class);
        }

        // Load translations nếu có
        // Cho phép package sử dụng các file ngôn ngữ (lang) của ứng dụng nếu có.
        if (is_dir(base_path('resources/lang'))) {
            $this->loadTranslationsFrom(base_path('resources/lang'), 'sao');
        }

        // Load views nếu có
        // Cho phép package sử dụng các file view của ứng dụng nếu có.
        if (is_dir(base_path('resources/views'))) {
            $this->loadViewsFrom(base_path('resources/views'), 'sao');
        }

        if (!$this->app->runningInConsole()) {
            return;
        }

        // Load migrations từ thư viện
        // Cho phép Laravel tự động nhận diện và chạy các file migration của package khi chạy artisan migrate.
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        
        // Load migrations từ ứng dụng nếu có (backward compatibility)
        // Nếu thư mục migrations của app tồn tại thì cũng nạp migrations ở đó (giữ tương thích cũ hoặc cho phép override migrations).
        if (is_dir(base_path('database/migrations'))) {
            $this->loadMigrationsFrom(base_path('database/migrations'));
        }

        // Register console commands
        // Đăng ký command tùy chỉnh cho artisan.
        $this->commands([
            \Saola\Core\Console\Commands\MakeModuleCommand::class,
            \Saola\Core\Console\Commands\InstallThemeCommand::class,
            \Saola\Core\Console\Commands\PublishSaolaMigrationsCommand::class,
            \Saola\Core\Console\Commands\PublishPackageAssetsCommand::class,
        ]);

        // Publish config file
        // Cho phép người dùng copy file cấu hình mặc định của package ra thư mục config của app để tùy chỉnh.
        $this->publishes([
            $this->resolvePackageConfigPath() => config_path('sao.php'),
        ], 'sao-config');

        // Publish migrations
        // Cho phép người dùng copy các file migration của package ra thư mục database/migrations của app để tùy chỉnh.
        $this->publishes([
            __DIR__ . '/../../database/migrations' => database_path('migrations'),
        ], 'sao-migrations');
    }

    protected function registerConfigAliases(): void
    {
        if (!$this->app->bound('config')) {
            return;
        }

        $config = $this->app['config'];
        $mergedConfig = $this->loadPackageConfig();

        foreach (self::CONFIG_NAMESPACES as $namespace) {
            $existingConfig = $config->get($namespace, []);
            if (is_array($existingConfig) && $existingConfig !== []) {
                $mergedConfig = array_replace_recursive($mergedConfig, $existingConfig);
            }
        }

        foreach (self::CONFIG_NAMESPACES as $namespace) {
            $config->set($namespace, $mergedConfig);
        }
    }

    protected function loadPackageConfig(): array
    {
        $config = require $this->resolvePackageConfigPath();

        return is_array($config) ? $config : [];
    }

    protected function resolvePackageConfigPath(): string
    {
        foreach (['sao.php', 'saola.php'] as $file) {
            $path = __DIR__ . '/../../config/' . $file;

            if (is_file($path)) {
                return $path;
            }
        }

        return __DIR__ . '/../../config/sao.php';
    }
}
