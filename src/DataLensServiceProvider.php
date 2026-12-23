<?php

namespace Padmission\DataLens;

use ArrayObject;
use Filament\Facades\Filament;
use Filament\Support\Assets\Asset;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Padmission\DataLens\Builder\DataLensRenderHook;
use Padmission\DataLens\Commands\CheckAndQueueScheduledReportsCommand;
use Padmission\DataLens\Commands\CheckSchemaCommand;
use Padmission\DataLens\Commands\ClearCacheCommand;
use Padmission\DataLens\Commands\DataLensCommand;
use Padmission\DataLens\Commands\PruneDraftsCommand;
use Padmission\DataLens\Commands\PruneExportsCommand;
use Padmission\DataLens\Commands\RefreshSchedulesCommand;
use Padmission\DataLens\Commands\SuggestExcludedColumnsCommand;
use Padmission\DataLens\Commands\UpgradeCommand;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Data\PanelRouteConfigurationData;
use Padmission\DataLens\Events\CustomReportUserAttached;
use Padmission\DataLens\Filters\Table\Strategies\CustomFieldFilterStrategy;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Listeners\SendReportSharedNotifications;
use Padmission\DataLens\Livewire\ExportProgress;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Observers\CacheInvalidationObserver;
use Padmission\DataLens\Observers\CustomFieldCacheInvalidationObserver;
use Padmission\DataLens\Policies\DefaultCustomReportPolicy;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Services\CacheInvalidator;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\CurrencyResolver;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Services\TimezoneResolver;
use Padmission\DataLens\Services\VirtualColumnQueryModifier;
use Padmission\DataLens\Support\MigrationPublisher;
use Padmission\DataLens\Support\SchemaStatus;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Widgets\WidgetServiceProvider;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Symfony\Component\Console\Output\OutputInterface;

class DataLensServiceProvider extends PackageServiceProvider
{
    public static string $name = 'data-lens';

    public static string $viewNamespace = 'data-lens';

    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package->name(static::$name)
            ->hasCommands($this->getCommands());

        $configFileName = $package->shortName();

        if (file_exists($package->basePath("/../config/{$configFileName}.php"))) {
            $package->hasConfigFile();
        }

        if (file_exists($package->basePath('/../database/migrations'))) {
            // Discover the whole migrations directory rather than naming each
            // file. A directory-driven publish (like Laravel's own
            // publishesMigrations()) means a newly added migration can never be
            // shipped unregistered — the class of bug that produced the 3.3.0
            // "Unknown column 'panel_id'" regression.
            $package->discoversMigrations();
        }

        if (file_exists($package->basePath('/../resources/lang'))) {
            $package->hasTranslations();
        }

        if (file_exists($package->basePath('/../resources/views'))) {
            $package->hasViews(static::$viewNamespace);
        }
    }

    public function register(): void
    {
        parent::register();

        $this->app->singleton(ColumnFormattingService::class);
        $this->app->singleton(TimezoneResolver::class);
        $this->app->singleton(CurrencyResolver::class);
        $this->app->scoped(SummaryDataService::class);
        $this->app->singleton(VirtualColumnQueryModifier::class);
        $this->app->bind(DataLensExportResultsJob::class);
        $this->app->scoped(CustomFieldFilterStrategy::FIELD_ROWS_CACHE, fn (): ArrayObject => new ArrayObject);
        // Scoped, not singleton: a pending entry a rollback orphaned must not carry over
        // into the next Octane request or queue job.
        $this->app->scoped(CacheInvalidator::class);
    }

    public function bootingPackage(): void
    {
        app(DataConfig::class)->enforceMorphMap([
            'field_expression' => FieldExpression::class,
            'relationship_expression' => RelationshipExpression::class,
            'aggregate_expression' => AggregateFilterExpression::class,
        ]);

        if (Utils::isTenantEnabled()) {
            foreach (Filament::getPanels() as $panel) {
                if ($tenantModel = $panel->getTenantModel()) {
                    $tenantModelInstance = app($tenantModel);

                    CustomReport::resolveRelationUsing('tenant', fn (CustomReport $customReport) => $customReport->belongsTo($tenantModel, Utils::getTenantKeyName()));

                    $tenantModelInstance->resolveRelationUsing('customReports', fn (Model $tenantModel) => $tenantModel->hasMany(CustomReport::class, Utils::getTenantKeyName()));
                }
            }
        }

        // Register widget service provider for Livewire component registration
        $this->app->register(WidgetServiceProvider::class);

        parent::bootingPackage();
    }

    /**
     * Publishes migrations added by an upgrade without a manual step: after
     * package:discover, which Laravel apps run on every composer install and
     * update, and before migrate, for builds that skip Composer scripts.
     */
    protected function publishMissingMigrationsAutomatically(): void
    {
        Event::listen(CommandFinished::class, function (CommandFinished $event): void {
            if ($event->command === 'package:discover') {
                $this->publishMissingMigrations($event->output);
            }
        });

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (in_array($event->command, ['migrate', 'migrate:fresh', 'migrate:refresh'], true)) {
                $this->publishMissingMigrations($event->output);
            }
        });
    }

    protected function publishMissingMigrations(OutputInterface $output): void
    {
        if (! MigrationPublisher::enabled()) {
            return;
        }

        foreach (app(MigrationPublisher::class)->publishMissing() as $fileName) {
            $output->writeln("  <info>Data Lens:</info> published migration database/migrations/{$fileName}");
        }
    }

    public function packageBooted(): void
    {
        FilamentAsset::register(
            $this->getAssets(),
            $this->getAssetPackageName()
        );

        FilamentAsset::registerScriptData(
            $this->getScriptData(),
            $this->getAssetPackageName()
        );

        FilamentIcon::register($this->getIcons());

        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_HEADER_ACTIONS_BEFORE,
            fn (array $scopes): Htmlable => FilamentView::renderHook(DataLensRenderHook::REPORT_LIST_HEADER_ACTIONS, scopes: $scopes),
            scopes: ListCustomReports::class,
        );

        if ($this->app->runningInConsole()) {
            $this->publishMissingMigrationsAutomatically();
        }

        if ($this->app->runningInConsole() && class_exists(AboutCommand::class)) {
            AboutCommand::add('Data Lens', fn (): array => [
                'Schema' => SchemaStatus::isBehind()
                    ? '<fg=yellow;options=bold>' . count(SchemaStatus::missing()) . ' item(s) missing — run data-lens:upgrade</>'
                    : 'up to date',
            ]);
        }

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'data-lens');

        Livewire::component('data-lens.export-progress', ExportProgress::class);

        // Always load web routes (downloads, etc.)
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        // Register global API routes only if no panels use per-panel routes
        if (Utils::isApiEnabled() && ! Utils::hasPerPanelRoutesConfigured()) {
            $this->registerApiRoutes();
        }

        // Register cache invalidation observers
        if (config('data-lens.cache.enabled', true)) {
            CacheInvalidationObserver::registerForDataLensModels();

            $this->app->booted(function (): void {
                CustomFieldCacheInvalidationObserver::registerForCustomFieldModels();
            });
        }

        // Register event listeners for user sharing notifications
        Event::listen(
            CustomReportUserAttached::class,
            SendReportSharedNotifications::class
        );

        // Register default policy for CustomReport unless host app has one
        if (! Gate::getPolicyFor(CustomReport::class)) {
            Gate::policy(CustomReport::class, DefaultCustomReportPolicy::class);
        }

        // Warn if tenant-sharing flags are enabled without tenancy
        $tenantSharingFlag = (bool) config('data-lens.features.sharing.tenant_sharing_enabled', false);
        $autoShareFlag = (bool) config('data-lens.features.sharing.auto_share_with_tenant', false);
        $tenancyEnabled = (bool) config('data-lens.tenant_aware', false);

        if (($tenantSharingFlag || $autoShareFlag) && ! $tenancyEnabled) {
            Log::warning('Data Lens: tenant_sharing_enabled / auto_share_with_tenant requires data-lens.tenant_aware=true. Flags will be ignored.');
        }

        if (app()->runningInConsole()) {
            foreach (app(Filesystem::class)->files(__DIR__ . '/../stubs/') as $file) {
                $this->publishes([
                    $file->getRealPath() => base_path("stubs/data-lens/{$file->getFilename()}"),
                ], 'data-lens-stubs');
            }
        }
    }

    protected function getAssetPackageName(): ?string
    {
        return 'padmission/data-lens';
    }

    /**
     * @return array<Asset>
     */
    protected function getAssets(): array
    {
        return [
            Js::make('data-lens-chart-plugin', __DIR__ . '/../resources/dist/data-lens-chart-plugin.js'),
        ];
    }

    /**
     * @return array<class-string>
     */
    protected function getCommands(): array
    {
        return [
            DataLensCommand::class,
            CheckAndQueueScheduledReportsCommand::class,
            SuggestExcludedColumnsCommand::class,
            ClearCacheCommand::class,
            CheckSchemaCommand::class,
            UpgradeCommand::class,
            PruneExportsCommand::class,
            PruneDraftsCommand::class,
            RefreshSchedulesCommand::class,
        ];
    }

    /**
     * @return array<string>
     */
    protected function getIcons(): array
    {
        return [];
    }

    /**
     * @return array<string>
     */
    protected function getRoutes(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getScriptData(): array
    {
        return [];
    }

    /**
     * Register API routes using simple configuration-driven approach.
     */
    protected function registerApiRoutes(): void
    {
        $apiConfig = config('data-lens.api', []);

        // Share the per-panel resolver so the global routes fail closed the
        // same way: the built-in auth is always part of the middleware stack.
        $routeConfig = new PanelRouteConfigurationData(
            apiPath: (string) ($apiConfig['path'] ?? 'api/data-lens/reports'),
        );

        Route::prefix($routeConfig->getApiPath())
            ->name('data-lens.api.')
            ->middleware($routeConfig->getApiMiddleware())
            ->group(function (): void {
                Route::get('{uuid}', [ReportController::class, 'show'])
                    ->name('reports.show')
                    ->where('uuid', '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}');

                Route::get('{uuid}/data', [ReportController::class, 'data'])
                    ->name('reports.data')
                    ->where('uuid', '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}');
            });
    }
}
