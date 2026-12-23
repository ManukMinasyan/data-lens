<?php

declare(strict_types=1);

use Filament\CustomDashboardsPlugin\Enums\MigrationName;
use Filament\CustomDashboardsPlugin\Models\DashboardWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensChartWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensStatsWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensSummaryTableWidget;

require_once __DIR__ . '/../Support/custom-dashboards-plugin-stubs.php';

function makeDashboardWidgetPlacement(array $attributes): Model
{
    $placement = class_exists(DashboardWidget::class)
        ? new DashboardWidget
        : new class extends Model
        {
            protected $casts = ['polling_interval' => 'integer'];
        };

    return $placement->setRawAttributes($attributes);
}

function widgetConfigWithRefreshInterval(string $type, ?int $refreshInterval): array
{
    return [
        'id' => 'widget_1',
        'title' => 'Test Widget',
        'type' => $type,
        'placement' => 'report_header',
        'configuration' => ['refreshInterval' => $refreshInterval],
        'styling' => [],
        'sort_order' => 0,
        'is_active' => true,
    ];
}

it('loads every custom dashboard widget alongside the plugin trait', function (string $widgetClass): void {
    expect(class_exists($widgetClass))->toBeTrue();
})->with([
    'chart widget' => DataLensChartWidget::class,
    'stats widget' => DataLensStatsWidget::class,
    'report table widget' => DataLensReportTableWidget::class,
    'summary table widget' => DataLensSummaryTableWidget::class,
]);

it('keeps getPollingInterval public on the chart and stats widgets', function (string $widgetClass): void {
    expect((new ReflectionMethod($widgetClass, 'getPollingInterval'))->isPublic())->toBeTrue();
})->with([
    'chart widget' => DataLensChartWidget::class,
    'stats widget' => DataLensStatsWidget::class,
]);

it('uses the dashboard placement polling interval saved by the plugin', function (string $widgetClass, string $type, int | string $storedInterval): void {
    $widget = new $widgetClass;
    $widget->widgetConfig = widgetConfigWithRefreshInterval($type, 60);
    $widget->dashboardWidget = makeDashboardWidgetPlacement(['polling_interval' => $storedInterval]);

    expect($widget->getPollingInterval())->toBe('15s');
})->with([
    'chart widget' => [DataLensChartWidget::class, 'chart'],
    'stats widget' => [DataLensStatsWidget::class, 'stats_overview'],
])->with([
    'integer' => 15,
    'numeric string from the database driver' => '15',
]);

it('falls back to the data lens refresh interval when the placement does not poll', function (string $widgetClass, string $type, array $placementAttributes): void {
    $widget = new $widgetClass;
    $widget->widgetConfig = widgetConfigWithRefreshInterval($type, 60);
    $widget->dashboardWidget = makeDashboardWidgetPlacement($placementAttributes);

    expect($widget->getPollingInterval())->toBe('60s');
})->with([
    'chart widget' => [DataLensChartWidget::class, 'chart'],
    'stats widget' => [DataLensStatsWidget::class, 'stats_overview'],
])->with([
    'refresh interval left blank' => [['polling_interval' => null]],
    'plugin 1.6 or 1.7 migration not run' => [[]],
]);

it('converts the placement polling interval exactly like the plugin does', function (int | string | null $storedInterval, ?string $expectedPollingInterval): void {
    Schema::table('migrations', function (Blueprint $table): void {
        $table->string('filament_cd')->nullable();
    });
    DB::table('migrations')->insert([
        'migration' => 'filament_cd_polling_interval',
        'batch' => 1,
        'filament_cd' => MigrationName::WidgetPollingInterval->value,
    ]);

    $placement = makeDashboardWidgetPlacement(['polling_interval' => $storedInterval]);

    $pluginWidget = new DataLensReportTableWidget;
    $pluginWidget->dashboardWidget = $placement;
    $pluginPollingInterval = (new ReflectionMethod($pluginWidget, 'getPollingInterval'))->invoke($pluginWidget);

    $chartWidget = new DataLensChartWidget;
    $chartWidget->dashboardWidget = $placement;
    $dataLensPollingInterval = (new ReflectionMethod($chartWidget, 'getCustomDashboardPollingInterval'))->invoke($chartWidget);

    expect($pluginPollingInterval)->toBe($expectedPollingInterval)
        ->and($dataLensPollingInterval)->toBe($pluginPollingInterval);
})->with([
    'integer' => [15, '15s'],
    'numeric string from the database driver' => ['15', '15s'],
    'blank' => [null, null],
])->skip(fn (): bool => ! defined(MigrationName::class . '::WidgetPollingInterval'), 'Requires the licensed filament/custom-dashboards-plugin 1.7+');
