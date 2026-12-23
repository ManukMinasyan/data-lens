<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Data\PanelRouteConfigurationData;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Components\ApiAccessComponent;
use Padmission\DataLens\Support\Utils;

uses(RefreshDatabase::class);

describe('Enterprise Integration', function () {
    test('enterprise scenario custom prefixes and additive auth middleware', function () {
        // Customer Scenario: Enterprise setup with custom route structure
        $enterprisePanel = Panel::make()
            ->id('enterprise')
            ->path('admin')
            ->middleware(['enterprise.global'], isPersistent: true)
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('system/api/internal/reports')
                    ->apiMiddleware(['enterprise.auth', 'enterprise.tenancy'])
                    ->hideAuthenticationUI()
            );

        Filament::registerPanel(fn () => $enterprisePanel);
        Filament::setCurrentPanel($enterprisePanel);

        // Create test report
        $report = CustomReport::factory()->create([
            'name' => 'Enterprise Sales Report',
            'settings' => [
                'filters' => [],
                'api' => ['enabled' => true],
            ],
        ]);

        // Verify route configuration
        $plugin = $enterprisePanel->getPlugin('data-lens');
        $routeConfig = $plugin->getPanelRouteConfiguration();

        expect('/' . $routeConfig->getApiPath())->toBe('/system/api/internal/reports');
        expect($routeConfig->getApiMiddleware())->toBe([DataLensApiAuth::class, 'enterprise.auth', 'enterprise.tenancy']);
        expect($routeConfig->hideAuthenticationUI)->toBeTrue();

        // Verify API endpoint URLs are correct in the UI
        $expectedApiUrl = url("/system/api/internal/reports/{$report->api_uuid}");
        $actualApiUrl = ApiAccessComponent::getReportInfoUrl($report->api_uuid);

        expect($actualApiUrl)->toBe($expectedApiUrl);
    });

    test('load balancer waf scenario', function () {
        // Customer Scenario: Load balancer behind WAF with different prefixes
        $publicPanel = Panel::make()
            ->id('public')
            ->path('api')
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('api/public/data-reports')
                    ->apiMiddleware(['throttle:api', 'cors']) // Append to default
            );

        Filament::registerPanel(fn () => $publicPanel);

        $plugin = $publicPanel->getPlugin('data-lens');
        $routeConfig = $plugin->getPanelRouteConfiguration();

        expect($routeConfig->getApiPath())->toBe('api/public/data-reports');

        // The specified middleware is appended to the built-in auth, never replacing it
        $expectedMiddleware = [DataLensApiAuth::class, 'throttle:api', 'cors'];
        expect($routeConfig->getApiMiddleware())->toBe($expectedMiddleware);
    });

    test('multi domain enterprise deployment', function () {
        // Customer Scenario: Multi-domain deployment

        // Admin on admin.company.com
        $adminPanel = Panel::make()
            ->id('admin')
            ->domain('admin.company.com')
            ->path('')
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('api/internal/data-lens')
                    ->apiMiddleware(['enterprise.admin.auth'])
                    ->hideAuthenticationUI()
            );

        // Customer portal on api.company.com
        $customerPanel = Panel::make()
            ->id('customer')
            ->domain('api.company.com')
            ->path('')
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('api/customer/data-lens')
                    ->apiMiddleware(['customer.auth'])
                    ->hideAuthenticationUI()
            );

        Filament::registerPanel(fn () => $adminPanel);
        Filament::registerPanel(fn () => $customerPanel);

        // Verify domain and middleware separation
        $adminConfig = $adminPanel->getPlugin('data-lens')->getPanelRouteConfiguration();
        $customerConfig = $customerPanel->getPlugin('data-lens')->getPanelRouteConfiguration();

        expect($adminConfig->getApiPath())->toBe('api/internal/data-lens');
        expect($customerConfig->getApiPath())->toBe('api/customer/data-lens');

        expect($adminConfig->getApiMiddleware())->toBe([DataLensApiAuth::class, 'enterprise.admin.auth']);
        expect($customerConfig->getApiMiddleware())->toBe([DataLensApiAuth::class, 'customer.auth']);
    });

    test('backward compatibility with existing installations', function () {
        // Default configuration should work without any changes
        $defaultPanel = Panel::make()
            ->id('default')
            ->plugin(DataLensPlugin::make());

        Filament::registerPanel(fn () => $defaultPanel);

        // Should use all defaults
        $plugin = $defaultPanel->getPlugin('data-lens');
        $routeConfig = $plugin->getPanelRouteConfiguration();

        expect($routeConfig->enableApiRoutes)->toBeTrue();
        expect($routeConfig->apiPath)->toBe('api/data-lens/reports');
        expect($routeConfig->hideAuthenticationUI)->toBeFalse();
        expect($routeConfig->middleware)->toBeEmpty();
    });

    test('service provider detects custom configurations', function () {
        // Before custom configuration
        expect(Utils::hasPerPanelRoutesConfigured())->toBeFalse();

        // Get the existing test panel and capture original configuration
        $testPanel = Filament::getPanel('test');
        $plugin = $testPanel->getPlugin('data-lens');

        // Capture original panelRouteConfiguration using reflection
        $reflection = new ReflectionClass($plugin);
        $property = $reflection->getProperty('panelRouteConfiguration');
        $property->setAccessible(true);
        $originalConfig = $property->getValue($plugin);

        try {
            // Modify the plugin configuration to have a custom prefix
            $plugin->apiPath('custom/api/reports');

            // Should now detect custom configuration
            expect(Utils::hasPerPanelRoutesConfigured())->toBeTrue();
        } finally {
            // Restore original configuration to avoid side effects
            $property->setValue($plugin, $originalConfig);
        }
    });

    test('api url generation respects panel configuration', function () {
        $customPanel = Panel::make()
            ->id('custom')
            ->plugin(
                DataLensPlugin::make()
                    ->apiPath('enterprise/api/reporting')
            );

        Filament::registerPanel(fn () => $customPanel);
        Filament::setCurrentPanel($customPanel);

        $report = CustomReport::factory()->create();

        // Test URL generation
        $expectedUrl = url("/enterprise/api/reporting/{$report->api_uuid}");
        $actualUrl = ApiAccessComponent::getReportInfoUrl($report->api_uuid);

        expect($actualUrl)->toBe($expectedUrl);
    });

    test('configuration data object validation', function () {
        // Test various configuration combinations
        $config1 = new PanelRouteConfigurationData(
            apiPath: 'system/api/reports',
            middleware: ['enterprise.auth'],
        );

        expect($config1->getApiPath())->toBe('system/api/reports');
        expect($config1->getApiMiddleware())->toBe([DataLensApiAuth::class, 'enterprise.auth']);

        $config2 = new PanelRouteConfigurationData(
            middleware: []
        );

        // An empty stack must never disable the built-in auth
        expect($config2->getApiMiddleware())->toBe([DataLensApiAuth::class]);
    });

    test('plugin fluent api chaining', function () {
        // Test the fluent API for enterprise configuration
        $plugin = DataLensPlugin::make()
            ->apiPath('system/api/internal/reports')
            ->apiMiddleware(['enterprise.auth', 'enterprise.tenancy'])
            ->hideAuthenticationUI();

        $config = $plugin->getPanelRouteConfiguration();

        expect($config->apiPath)->toBe('system/api/internal/reports');
        expect($config->middleware)->toBe(['enterprise.auth', 'enterprise.tenancy']);
        expect($config->hideAuthenticationUI)->toBeTrue();
    });
});
