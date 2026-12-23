<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Data\PanelRouteConfigurationData;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Support\Utils;

uses(RefreshDatabase::class);

describe('Per Panel Routes', function () {
    test('admin panel can configure custom api routes', function () {
        // Create admin panel with enterprise configuration
        $adminPanel = Panel::make()
            ->id('admin')
            ->path('admin')
            ->middleware(['enterprise.tenancy'], isPersistent: true)
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('system/api/internal/reports')
                    ->apiMiddleware(['enterprise.auth', 'enterprise.audit'])
                    ->hideAuthenticationUI()
            );

        Filament::registerPanel(fn () => $adminPanel);

        // Verify plugin configuration
        $plugin = $adminPanel->getPlugin('data-lens');
        expect($plugin)->toBeInstanceOf(DataLensPlugin::class);

        $routeConfig = $plugin->getPanelRouteConfiguration();
        expect($routeConfig->apiPath)->toBe('system/api/internal/reports');
        expect($routeConfig->getApiPath())->toBe('system/api/internal/reports');
        expect($routeConfig->hideAuthenticationUI)->toBeTrue();
        // Custom middleware is additive: the built-in auth is always kept in front of it.
        expect($routeConfig->getApiMiddleware())->toBe([DataLensApiAuth::class, 'enterprise.auth', 'enterprise.audit']);
    });

    test('user panel can have different configuration', function () {
        // Create user panel with basic configuration
        $userPanel = Panel::make()
            ->id('user')
            ->path('user')
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('api/public/data-reports')
                    ->apiMiddleware([DataLensApiAuth::class, 'basic.auth'])
            );

        Filament::registerPanel(fn () => $userPanel);

        // Verify different configuration
        $plugin = $userPanel->getPlugin('data-lens');
        $routeConfig = $plugin->getPanelRouteConfiguration();

        expect($routeConfig->apiPath)->toBe('api/public/data-reports');
        expect($routeConfig->getApiPath())->toBe('api/public/data-reports');
        expect($routeConfig->hideAuthenticationUI)->toBeFalse();

        // An explicitly listed built-in auth keeps its position and is not duplicated
        $expectedMiddleware = [DataLensApiAuth::class, 'basic.auth'];
        expect($routeConfig->getApiMiddleware())->toBe($expectedMiddleware);
    });

    test('multiple panels can coexist with different routes', function () {
        // Admin panel
        $adminPanel = Panel::make()
            ->id('admin')
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('admin/api/reports')
                    ->apiMiddleware(['admin.auth'])
            );

        // Customer panel
        $customerPanel = Panel::make()
            ->id('customer')
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('customer/api/reports')
                    ->apiMiddleware(['customer.auth'])
            );

        Filament::registerPanel(fn () => $adminPanel);
        Filament::registerPanel(fn () => $customerPanel);

        // Verify both panels have independent configurations
        $adminConfig = $adminPanel->getPlugin('data-lens')->getPanelRouteConfiguration();
        $customerConfig = $customerPanel->getPlugin('data-lens')->getPanelRouteConfiguration();

        expect($adminConfig->getApiPath())->toBe('admin/api/reports');
        expect($customerConfig->getApiPath())->toBe('customer/api/reports');

        expect($adminConfig->getApiMiddleware())->toBe([DataLensApiAuth::class, 'admin.auth']);
        expect($customerConfig->getApiMiddleware())->toBe([DataLensApiAuth::class, 'customer.auth']);
    });

    test('backward compatibility with no panel configuration', function () {
        // Panel with default DataLens plugin (no custom configuration)
        $defaultPanel = Panel::make()
            ->id('default')
            ->plugin(DataLensPlugin::make());

        Filament::registerPanel(fn () => $defaultPanel);

        // Should use default configuration
        $plugin = $defaultPanel->getPlugin('data-lens');
        $routeConfig = $plugin->getPanelRouteConfiguration();

        expect($routeConfig->apiPath)->toBe('api/data-lens/reports');
        expect($routeConfig->getApiPath())->toBe('api/data-lens/reports');
        expect($routeConfig->hideAuthenticationUI)->toBeFalse();
        expect($routeConfig->middleware)->toBeNull();

        // Should use default middleware from config
        expect($routeConfig->getApiMiddleware())->toBe([
            DataLensApiAuth::class,
        ]);
    });

    test('route configuration can disable api routes per panel', function () {
        $panelWithoutApi = Panel::make()
            ->id('no-api')
            ->plugin(
                DataLensPlugin::make()
                    ->disableApiRoutes()
            );

        Filament::registerPanel(fn () => $panelWithoutApi);

        $routeConfig = $panelWithoutApi->getPlugin('data-lens')->getPanelRouteConfiguration();
        expect($routeConfig->enableApiRoutes)->toBeFalse();
    });

    test('configuration data object works correctly', function () {
        $config = new PanelRouteConfigurationData(
            apiPath: 'system/api/reports',
            middleware: ['enterprise.auth'],
            hideAuthenticationUI: true
        );

        expect($config->getApiPath())->toBe('system/api/reports');
        expect($config->getApiMiddleware())->toBe([DataLensApiAuth::class, 'enterprise.auth']);
        expect($config->hideAuthenticationUI)->toBeTrue();
    });

    test('utils correctly detects per panel routes configured', function () {
        // Get the existing test panel and modify its plugin configuration
        $testPanel = Filament::getPanel('test');
        $plugin = $testPanel->getPlugin('data-lens');

        // Modify the plugin configuration to have a custom prefix
        $plugin->apiPath('custom/api/reports');

        // Now test that hasPerPanelRoutesConfigured detects this
        expect(Utils::hasPerPanelRoutesConfigured())->toBeTrue();
    });
});
