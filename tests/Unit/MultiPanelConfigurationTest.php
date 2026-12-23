<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Padmission\DataLens\DataLensPlugin;

describe('Multi Panel Configuration', function () {
    test('plugin can be registered on multiple panels with different configurations', function () {
        // Create first panel with specific configuration
        $adminPanel = Panel::make()
            ->id('admin')
            ->plugin(
                DataLensPlugin::make()
                    ->slug('admin-reports')
                    ->navigationGroup('Admin Analytics')
                    ->navigationLabel('Admin Reports')
                    ->navigationSort(10)
            );

        // Create second panel with different configuration
        $userPanel = Panel::make()
            ->id('user')
            ->plugin(
                DataLensPlugin::make()
                    ->slug('user-reports')
                    ->navigationGroup('User Dashboard')
                    ->navigationLabel('My Reports')
                    ->navigationSort(5)
            );

        Filament::registerPanel(fn () => $adminPanel);
        Filament::registerPanel(fn () => $userPanel);

        $adminPlugin = $adminPanel->getPlugin('data-lens');
        $userPlugin = $userPanel->getPlugin('data-lens');

        expect($adminPlugin->getSlug())->toBe('admin-reports');
        expect($adminPlugin->getNavigationGroup())->toBe('Admin Analytics');
        expect($adminPlugin->getNavigationLabel())->toBe('Admin Reports');
        expect($adminPlugin->getNavigationSort())->toBe(10);

        expect($userPlugin->getSlug())->toBe('user-reports');
        expect($userPlugin->getNavigationGroup())->toBe('User Dashboard');
        expect($userPlugin->getNavigationLabel())->toBe('My Reports');
        expect($userPlugin->getNavigationSort())->toBe(5);
    });

    test('resource returns correct configuration for current panel', function () {
        $customPanel = Panel::make()
            ->id('custom')
            ->plugin(
                DataLensPlugin::make()
                    ->navigationIcon('heroicon-o-chart-pie')
                    ->cluster('Analytics')
            );

        Filament::registerPanel(fn () => $customPanel);
        Filament::setCurrentPanel($customPanel);

        $plugin = $customPanel->getPlugin('data-lens');

        expect($plugin->getNavigationIcon())->toBe('heroicon-o-chart-pie');
        expect($plugin->getCluster())->toBe('Analytics');
    });

    test('backward compatibility when no panel context', function () {
        // When no specific panel context, should use defaults
        $defaultPlugin = DataLensPlugin::make();

        expect($defaultPlugin->getSlug())->toBe('custom-reports');
        expect($defaultPlugin->getNavigationIcon())->toBeNull();
        expect($defaultPlugin->getNavigationGroup())->toBeNull();
        expect($defaultPlugin->getNavigationSort())->not->toBeNull(); // Returns a default value
        expect($defaultPlugin->getCluster())->toBeNull();
    });

    test('navigation can be disabled per panel', function () {
        $hiddenNavPanel = Panel::make()
            ->id('hidden-nav')
            ->plugin(
                DataLensPlugin::make()
                    ->shouldRegisterNavigation(false)
            );

        Filament::registerPanel(fn () => $hiddenNavPanel);

        $plugin = $hiddenNavPanel->getPlugin('data-lens');
        expect($plugin->getShouldRegisterNavigation())->toBeFalse();
    });

    test('cluster configuration per panel', function () {
        $clusteredPanel = Panel::make()
            ->id('clustered')
            ->plugin(
                DataLensPlugin::make()
                    ->cluster('DataAnalytics')
            );

        Filament::registerPanel(fn () => $clusteredPanel);

        $plugin = $clusteredPanel->getPlugin('data-lens');
        expect($plugin->getCluster())->toBe('DataAnalytics');
    });

    test('no route conflicts between panels', function () {
        // Test that multiple panels with different slugs don't conflict
        $panel1 = Panel::make()
            ->id('panel1')
            ->plugin(DataLensPlugin::make()->slug('reports-v1'));

        $panel2 = Panel::make()
            ->id('panel2')
            ->plugin(DataLensPlugin::make()->slug('reports-v2'));

        Filament::registerPanel(fn () => $panel1);
        Filament::registerPanel(fn () => $panel2);

        expect($panel1->getPlugin('data-lens')->getSlug())->toBe('reports-v1');
        expect($panel2->getPlugin('data-lens')->getSlug())->toBe('reports-v2');
    });

    test('fallback to default values when not set on plugin', function () {
        $minimalPanel = Panel::make()
            ->id('minimal')
            ->plugin(DataLensPlugin::make()); // No custom configuration

        Filament::registerPanel(fn () => $minimalPanel);

        $plugin = $minimalPanel->getPlugin('data-lens');

        // Should use defaults from Utils class
        expect($plugin->getSlug())->toBe('custom-reports');
        expect($plugin->getNavigationLabel())->toBeNull();
        expect($plugin->getNavigationIcon())->toBeNull();
        expect($plugin->getShouldRegisterNavigation())->toBeTrue();
    });

    test('report info section visibility can be controlled per panel', function () {
        $panelWithInfo = Panel::make()
            ->id('with-info')
            ->plugin(DataLensPlugin::make()->showReportInfoSection());

        $panelWithoutInfo = Panel::make()
            ->id('without-info')
            ->plugin(DataLensPlugin::make()->hideReportInfoSection());

        Filament::registerPanel(fn () => $panelWithInfo);
        Filament::registerPanel(fn () => $panelWithoutInfo);

        $pluginWithInfo = $panelWithInfo->getPlugin('data-lens');
        $pluginWithoutInfo = $panelWithoutInfo->getPlugin('data-lens');

        expect($pluginWithInfo->getShowReportInfoSection())->toBeTrue();
        expect($pluginWithoutInfo->getShowReportInfoSection())->toBeFalse();
    });

    test('report info section defaults to not visible when not configured', function () {
        $defaultPanel = Panel::make()
            ->id('default')
            ->plugin(DataLensPlugin::make());

        Filament::registerPanel(fn () => $defaultPanel);

        $plugin = $defaultPanel->getPlugin('data-lens');

        expect($plugin->getShowReportInfoSection())->toBeFalse();
    });
});
