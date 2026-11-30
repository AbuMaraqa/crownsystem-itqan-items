<?php

namespace Modules\Core\Providers;

use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Scout\EngineManager;
use Maatwebsite\Excel\Exporter;
use Maatwebsite\Excel\Importer;
use Meilisearch\Client as MeilisearchClient;
use Modules\Core\Console\Commands\ItqanImport;
use Modules\Core\Console\Commands\SyncSearchIndex;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Entities\User;
use Modules\Core\Interfaces\ExcelServiceInterface;
use Modules\Core\Interfaces\TransactionLoggerInterface;
use Modules\Core\Services\CalendarService;
use Modules\Core\Services\ExcelService;
use Modules\Core\Services\PdfService;
use Modules\Core\Services\TransactionLoggerService;
use Modules\Core\Support\Itqan\ItqanStages;
use Modules\Core\Support\Search\ResilientMeilisearchEngine;
use Modules\Core\Support\Search\SearchIndex;
use Nwidart\Modules\Traits\PathNamespace;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class CoreServiceProvider extends ServiceProvider
{
    use PathNamespace;

    protected string $name = 'Core';

    protected string $nameLower = 'core';

    /**
     * Boot the application events.
     */
    public function boot(): void
    {
        $this->registerCommands();
        $this->registerCommandSchedules();
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->loadMigrationsFrom(module_path($this->name, 'database/migrations'));

        $this->app->singleton(PdfService::class, function () {
            return new PdfService;
        });

        $this->app->singleton(ExcelService::class, function ($app) {
            return new ExcelService(
                $app->make(Exporter::class),
                $app->make(Importer::class)
            );
        });

        $this->app->bind(ExcelServiceInterface::class, ExcelService::class);

        $this->app->bind(
            TransactionLoggerInterface::class,
            TransactionLoggerService::class
        );
        //        $this->callSeeder();
    }

    /**
     * Registration the service provider.
     */
    public function register(): void
    {
        $this->app->register(EventServiceProvider::class);
        $this->app->register(RouteServiceProvider::class);
        $this->app->register(RepositoryServiceProvider::class);
        $this->app->register(ModulePackageServiceProvider::class);
        $this->app->register(SidebarServiceProvider::class);

        // سجل مراحل نقل إتقان: كل وحدة تضيف مراحلها اليه.
        $this->app->singleton(ItqanStages::class);

        // تقويم النظام: كل وحدة تضيف مصادر تواريخها اليه.
        $this->app->singleton(CalendarService::class);

        $this->registerSearchEngine();
    }

    /**
     * محرك البحث (Scout + Meilisearch): عميل بمهلة قصيرة، ومحرك لا يُفشل الحفظ اذا توقف
     * الخادم (ResilientMeilisearchEngine)، وجداول Core المفهرسة.
     */
    protected function registerSearchEngine(): void
    {
        $this->app->singleton(MeilisearchClient::class, fn () => new MeilisearchClient(
            (string) config('scout.meilisearch.host'),
            config('scout.meilisearch.key'),
            new GuzzleClient([
                'connect_timeout' => config('scout.meilisearch.connect_timeout', 1),
                'timeout' => config('scout.meilisearch.timeout', 5),
            ]),
        ));

        $this->app->resolving(EngineManager::class, function (EngineManager $manager): void {
            $manager->extend('meilisearch', fn ($app) => new ResilientMeilisearchEngine(
                $app->make(MeilisearchClient::class),
                (bool) config('scout.soft_delete', false),
                config('scout.meilisearch', []),
            ));
        });

        SearchIndex::register(User::class);
    }

    /**
     * Registration commands in the format of Command::class
     */
    protected function registerCommands(): void
    {
        $this->commands([
            ItqanImport::class,
            SyncSearchIndex::class,
        ]);

        // scout:sync-index-settings يقرأ الاعدادات من config، وهي في الموديلات (SearchIndex::settings).
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'scout:sync-index-settings') {
                config(['scout.meilisearch.index-settings' => SearchIndex::settings()]);
            }
        });
    }

    /**
     * Registration command Schedules.
     */
    protected function registerCommandSchedules(): void
    {
        // ما فات فهرس البحث وقت توقف خادم Meilisearch يُعاد بناؤه حين يعود.
        $this->app->booted(function (): void {
            if (SearchIndex::configured()) {
                $this->app->make(Schedule::class)->command('search:sync --stale')
                    ->everyTenMinutes()
                    ->withoutOverlapping()
                    ->runInBackground();
            }
        });
    }

    /**
     * Registration translations.
     */
    public function registerTranslations(): void
    {
        $langPath = module_path($this->name, 'Lang');

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, $this->nameLower);
            $this->loadJsonTranslationsFrom($langPath);
        } else {
            $this->loadTranslationsFrom(module_path($this->name, 'Lang'), $this->nameLower);
            $this->loadJsonTranslationsFrom(module_path($this->name, 'Lang'));
        }
    }

    /**
     * Registration config.
     */
    protected function registerConfig(): void
    {
        $configPath = module_path($this->name, config('modules.paths.generator.config.path'));

        if (is_dir($configPath)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($configPath));

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $config = str_replace($configPath.DIRECTORY_SEPARATOR, '', $file->getPathname());
                    $config_key = str_replace([DIRECTORY_SEPARATOR, '.php'], ['.', ''], $config);
                    $segments = explode('.', $this->nameLower.'.'.$config_key);

                    // Remove duplicated adjacent segments
                    $normalized = [];
                    foreach ($segments as $segment) {
                        if (end($normalized) !== $segment) {
                            $normalized[] = $segment;
                        }
                    }

                    $key = ($config === 'config.php') ? $this->nameLower : implode('.', $normalized);

                    $this->publishes([$file->getPathname() => config_path($config)], 'config');
                    $this->merge_config_from($file->getPathname(), $key);
                }
            }
        }
    }

    /**
     * Merge config from the given path recursively.
     */
    protected function merge_config_from(string $path, string $key): void
    {
        $existing = config($key, []);
        $module_config = require $path;

        config([$key => array_replace_recursive($existing, $module_config)]);
    }

    /**
     * Registration views.
     */
    public function registerViews(): void
    {
        $viewPath = resource_path('views/modules/'.$this->nameLower);
        $sourcePath = module_path($this->name, 'resources/views');

        $this->publishes([$sourcePath => $viewPath], ['views', $this->nameLower.'-module-views']);

        $this->loadViewsFrom(array_merge($this->getPublishableViewPaths(), [$sourcePath]), $this->nameLower);

        Blade::componentNamespace(config('modules.namespace').'\\'.$this->name.'\\View\\Components', $this->nameLower);
    }

    /**
     * Get the services provided by the provider.
     */
    public function provides(): array
    {
        return [];
    }

    private function getPublishableViewPaths(): array
    {
        $paths = [];
        foreach (config('view.paths') as $path) {
            if (is_dir($path.'/modules/'.$this->nameLower)) {
                $paths[] = $path.'/modules/'.$this->nameLower;
            }
        }

        return $paths;
    }

    protected function callSeeder()
    {
        $seeder = new CoreDatabaseSeeder;
        $seeder->run();
    }
}
