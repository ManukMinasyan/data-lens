<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Padmission\DataLens\Data\PanelRouteConfigurationData;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Http\Middleware\PanelAwareApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

/**
 * Registers a panel's routes the same way `filament/filament/routes/web.php` does,
 * so the assertions below exercise the real route stack produced by
 * `HasPerPanelRoutes::registerPanelApiRoutes()`.
 */
function registerFilamentPanelRoutes(Panel $panel): void
{
    Route::name('filament.')
        ->group(function () use ($panel): void {
            Route::middleware($panel->getMiddleware())
                ->name("{$panel->getId()}.")
                ->prefix($panel->getPath())
                ->group(function () use ($panel): void {
                    foreach ($panel->getRoutes() as $routes) {
                        $routes($panel);
                    }
                });
        });

    Route::getRoutes()->refreshNameLookups();
}

function createApiKeyProtectedReport(string $apiKey): CustomReport
{
    return CustomReport::factory()->createSimple([
        'api_uuid' => (string) Str::uuid(),
        'creator_id' => User::factory()->create()->id,
        'data_model' => User::class,
        'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        'columns' => [
            [
                'field' => 'name',
                'label' => 'Name',
                'type' => ColumnType::TEXT->value,
            ],
        ],
    ]);
}

describe('Panel API middleware fails closed', function () {
    beforeEach(function () {
        config(['data-lens.api.ip_whitelist' => []]);
    });

    test('keeps built-in api auth when a panel sets an empty middleware stack', function () {
        $config = new PanelRouteConfigurationData(middleware: []);

        expect($config->getApiMiddleware())->toContain(DataLensApiAuth::class);
    });

    test('keeps built-in api auth alongside a custom middleware stack', function () {
        $config = new PanelRouteConfigurationData(middleware: ['throttle:60,1']);

        expect($config->getApiMiddleware())
            ->toContain(DataLensApiAuth::class)
            ->toContain('throttle:60,1');
    });

    test('leaves the default middleware stack unchanged', function () {
        $config = new PanelRouteConfigurationData;

        expect($config->middleware)->toBeNull();
        expect($config->getApiMiddleware())->toBe([DataLensApiAuth::class]);
    });

    test('keeps built-in api auth when the published config middleware is emptied', function () {
        config(['data-lens.api.middleware' => []]);

        expect((new PanelRouteConfigurationData)->getApiMiddleware())
            ->toBe([DataLensApiAuth::class]);

        expect((new PanelRouteConfigurationData(middleware: ['throttle:60,1']))->getApiMiddleware())
            ->toBe([DataLensApiAuth::class, 'throttle:60,1']);
    });

    test('lists the built-in api auth exactly once and preserves the host ordering', function () {
        $config = new PanelRouteConfigurationData(middleware: [DataLensApiAuth::class, 'basic.auth']);

        $middleware = $config->getApiMiddleware();

        expect(array_keys($middleware, DataLensApiAuth::class, true))->toHaveCount(1);
        expect($middleware)->toBe([DataLensApiAuth::class, 'basic.auth']);
    });

    test('registers per-panel api routes with the built-in auth even for an empty middleware stack', function () {
        $panel = Panel::make()
            ->id('empty-middleware')
            ->path('empty-middleware')
            ->plugin(DataLensPlugin::make()->apiMiddleware([]));

        Filament::registerPanel(fn () => $panel);
        registerFilamentPanelRoutes($panel);

        $route = Route::getRoutes()->getByName('filament.empty-middleware.data-lens.api.reports.data');

        expect($route)->not->toBeNull();
        expect($route->gatherMiddleware())->toContain(DataLensApiAuth::class);
    });

    test('does not expose report data unauthenticated when a panel sets an empty middleware stack', function () {
        $panel = Panel::make()
            ->id('empty-middleware')
            ->path('empty-middleware')
            ->plugin(DataLensPlugin::make()->apiMiddleware([]));

        Filament::registerPanel(fn () => $panel);
        registerFilamentPanelRoutes($panel);

        $report = createApiKeyProtectedReport(Str::random(64));

        $this->getJson("/empty-middleware/api/data-lens/reports/{$report->api_uuid}/data")
            ->assertStatus(401);
    });

    test('does not expose report metadata unauthenticated when a panel sets an empty middleware stack', function () {
        $panel = Panel::make()
            ->id('empty-middleware')
            ->path('empty-middleware')
            ->plugin(DataLensPlugin::make()->apiMiddleware([]));

        Filament::registerPanel(fn () => $panel);
        registerFilamentPanelRoutes($panel);

        $report = createApiKeyProtectedReport(Str::random(64));

        $this->getJson("/empty-middleware/api/data-lens/reports/{$report->api_uuid}")
            ->assertStatus(401);
    });

    test('still applies custom middleware additively alongside the built-in auth', function () {
        $apiKey = Str::random(64);

        $panel = Panel::make()
            ->id('additive-middleware')
            ->path('additive-middleware')
            ->plugin(DataLensPlugin::make()->apiMiddleware(['throttle:60,1']));

        Filament::registerPanel(fn () => $panel);
        registerFilamentPanelRoutes($panel);

        $route = Route::getRoutes()->getByName('filament.additive-middleware.data-lens.api.reports.data');

        expect($route->gatherMiddleware())
            ->toContain(DataLensApiAuth::class)
            ->toContain('throttle:60,1');

        $report = createApiKeyProtectedReport($apiKey);

        $this->getJson("/additive-middleware/api/data-lens/reports/{$report->api_uuid}/data")
            ->assertStatus(401);

        $this->withHeader('X-API-Key', $apiKey)
            ->getJson("/additive-middleware/api/data-lens/reports/{$report->api_uuid}/data")
            ->assertStatus(200);
    });

    test('runs the built-in api auth exactly once when it is stacked more than once', function () {
        $apiKey = Str::random(64);

        $panel = Panel::make()
            ->id('duplicated-middleware')
            ->path('duplicated-middleware')
            ->plugin(DataLensPlugin::make()->apiMiddleware([DataLensApiAuth::class]));

        Filament::registerPanel(fn () => $panel);
        registerFilamentPanelRoutes($panel);

        $route = Route::getRoutes()->getByName('filament.duplicated-middleware.data-lens.api.reports.data');

        expect(array_keys($route->gatherMiddleware(), DataLensApiAuth::class, true))->toHaveCount(1);

        $report = createApiKeyProtectedReport($apiKey);

        $this->withHeader('X-API-Key', $apiKey)
            ->getJson("/duplicated-middleware/api/data-lens/reports/{$report->api_uuid}/data")
            ->assertStatus(200);
    });

    test('resolves the report once when the panel-aware alias is stacked behind the built-in auth', function () {
        $apiKey = Str::random(64);
        $report = createApiKeyProtectedReport($apiKey);

        Route::get('dedup-check/{uuid}', fn (): array => ['ok' => true])
            ->middleware([DataLensApiAuth::class, PanelAwareApiAuth::class]);

        $reportLookups = 0;
        DB::listen(function ($query) use (&$reportLookups): void {
            if (str_contains($query->sql, 'api_uuid')) {
                $reportLookups++;
            }
        });

        $this->withHeader('X-API-Key', $apiKey)
            ->getJson("/dedup-check/{$report->api_uuid}")
            ->assertStatus(200);

        expect($reportLookups)->toBe(1);
    });

    test('the panel-aware alias never lets a panel middleware stack skip authentication', function () {
        Filament::getPanel('test')->getPlugin('data-lens')->apiMiddleware(['enterprise.auth']);

        $report = createApiKeyProtectedReport(Str::random(64));

        // Mirrors the panel route name the alias inspects to detect the panel context.
        Route::get('panel-aware-check/{uuid}', fn (): array => ['ok' => true])
            ->name('filament.test.data-lens.api.bypass-check')
            ->middleware([PanelAwareApiAuth::class]);

        $this->getJson("/panel-aware-check/{$report->api_uuid}")
            ->assertStatus(401);
    });
});
