<?php

use Padmission\DataLens\Data\Summaries\ProcessingHintsData;
use Padmission\DataLens\Data\Widgets\StatWidgetConfigurationData;
use Padmission\DataLens\Data\Widgets\WidgetCollectionData;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Tests\Fixtures\Models\User;

test('can create empty summary without widgets', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Widget Test Summary',
    ]);

    // Verify that the summary can be created successfully
    expect($summary->exists)->toBeTrue()
        ->and($summary->widget_configurations)->toBe([])
        ->and($summary->getWidgets()->widgets)->toHaveCount(0);
});

test('can get widgets from summary model', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->withBasicWidgets()->create([
        'custom_report_id' => $report->id,
    ]);

    $widgets = $summary->getWidgets();

    expect($widgets)->toBeInstanceOf(WidgetCollectionData::class)
        ->and($widgets->widgets)->toHaveCount(2);

    $statsWidget = $widgets->widgets->first(fn ($w) => $w->type->value === 'stats_overview');
    $chartWidget = $widgets->widgets->first(fn ($w) => $w->type->value === 'chart');

    expect($statsWidget)->not->toBeNull()
        ->and($statsWidget->title)->toBe('Stats Overview Widget')
        ->and($statsWidget->placement)->toBe('report_header')
        ->and($chartWidget)->not->toBeNull()
        ->and($chartWidget->title)->toBe('Chart Widget')
        ->and($chartWidget->placement)->toBe('report_footer');
});

test('can filter widgets by placement', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->withBasicWidgets()->create([
        'custom_report_id' => $report->id,
    ]);

    $headerWidgets = $summary->getActiveWidgetsForPlacement('report_header');
    $footerWidgets = $summary->getActiveWidgetsForPlacement('report_footer');

    expect($headerWidgets)->toHaveCount(1)
        ->and($footerWidgets)->toHaveCount(1)
        ->and($headerWidgets->first()->type->value)->toBe('stats_overview')
        ->and($footerWidgets->first()->type->value)->toBe('chart');
});

test('can create different widget types', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    // Test stats overview widget
    $statsWidget = [
        'id' => fake()->uuid,
        'title' => 'Test Stats Widget',
        'type' => 'stats_overview',
        'placement' => 'report_header',
        'configuration' => [
            'columnSpan' => '2',
        ],
        'styling' => [],
        'sort_order' => 0,
        'is_active' => true,
    ];

    // Test chart widget with axis configuration
    $chartWidget = [
        'id' => fake()->uuid,
        'title' => 'Test Chart Widget',
        'type' => 'chart',
        'placement' => 'report_footer',
        'configuration' => [
            'columnSpan' => '12',
            'chartType' => 'bar',
            'xAxisField' => 'created_at',
            'xAxisType' => 'time',
            'yAxisField' => 'count',
            'yAxisType' => 'linear',
            'xAxisLabel' => 'Date',
            'yAxisLabel' => 'Count',
        ],
        'styling' => [],
        'sort_order' => 0,
        'is_active' => true,
    ];

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [$statsWidget, $chartWidget],
    ]);

    $widgets = $summary->getWidgets()->widgets;

    expect($widgets)->toHaveCount(2);

    $stats = $widgets->first(fn ($w) => $w->type === WidgetType::STATS_OVERVIEW);
    $chart = $widgets->first(fn ($w) => $w->type === WidgetType::CHART);

    expect($stats->title)->toBe('Test Stats Widget')
        ->and($chart->title)->toBe('Test Chart Widget')
        ->and($chart->configuration->chartType)->toBe('bar')
        ->and($chart->configuration->xAxisField)->toBe('created_at')
        ->and($chart->configuration->yAxisField)->toBe('count');
});

test('can create widget data from array', function () {
    $widgetData = WidgetData::fromArray([
        'id' => 'test-widget-123',
        'title' => 'Test Widget',
        'type' => 'stats_overview',
        'placement' => 'report_header',
        'configuration' => [
            'columnSpan' => '2',
        ],
        'styling' => [],
        'sort_order' => 0,
        'is_active' => true,
    ]);

    expect($widgetData->id)->toBe('test-widget-123')
        ->and($widgetData->title)->toBe('Test Widget')
        ->and($widgetData->type)->toBe(WidgetType::STATS_OVERVIEW)
        ->and($widgetData->placement)->toBe('report_header')
        ->and($widgetData->isActive)->toBeTrue()
        ->and($widgetData->configuration->columnSpan)->toBe('2');
});

test('can remove widget from widget collection', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $widgetId = fake()->uuid;
    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => $widgetId,
                'title' => 'Widget to Remove',
                'type' => 'stats_overview',
                'placement' => 'report_header',
                'configuration' => [
                    'columnSpan' => '1',
                ],
                'styling' => [],
                'sort_order' => 0,
                'is_active' => true,
            ],
        ],
    ]);

    expect($summary->getWidgets()->widgets)->toHaveCount(1);

    $widgets = $summary->getWidgets();
    $updatedWidgets = $widgets->removeWidget($widgetId);

    expect($updatedWidgets->widgets)->toHaveCount(0);
});

test('widget configuration includes axis settings for charts', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => fake()->uuid,
                'title' => 'Chart with Axis Config',
                'type' => 'chart',
                'placement' => 'report_header',
                'configuration' => [
                    'columnSpan' => '2',
                    'chartType' => 'line',
                    'xAxisField' => 'date_field',
                    'xAxisType' => 'time',
                    'yAxisField' => 'value_field',
                    'yAxisType' => 'linear',
                    'xAxisLabel' => 'Time Period',
                    'yAxisLabel' => 'Value',
                ],
                'styling' => [],
                'sort_order' => 0,
                'is_active' => true,
            ],
        ],
    ]);

    $chartWidget = $summary->getWidgets()->widgets->first();

    expect($chartWidget->type)->toBe(WidgetType::CHART)
        ->and($chartWidget->configuration->chartType)->toBe('line')
        ->and($chartWidget->configuration->xAxisField)->toBe('date_field')
        ->and($chartWidget->configuration->xAxisType)->toBe('time')
        ->and($chartWidget->configuration->yAxisField)->toBe('value_field')
        ->and($chartWidget->configuration->yAxisType)->toBe('linear')
        ->and($chartWidget->configuration->xAxisLabel)->toBe('Time Period')
        ->and($chartWidget->configuration->yAxisLabel)->toBe('Value');
});

test('can handle different placement options', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => fake()->uuid,
                'title' => 'Header Widget',
                'type' => 'stats_overview',
                'placement' => 'report_header',
                'configuration' => ['columnSpan' => '1'],
                'styling' => [],
                'sort_order' => 0,
                'is_active' => true,
            ],
            [
                'id' => fake()->uuid,
                'title' => 'Footer Widget',
                'type' => 'chart',
                'placement' => 'report_footer',
                'configuration' => ['columnSpan' => '2', 'chartType' => 'pie'],
                'styling' => [],
                'sort_order' => 1,
                'is_active' => true,
            ],
        ],
    ]);

    expect($summary->getActiveWidgetsForPlacement('report_header'))->toHaveCount(1)
        ->and($summary->getActiveWidgetsForPlacement('report_footer'))->toHaveCount(1)
        ->and($summary->getActiveWidgetsForPlacement('nonexistent'))->toHaveCount(0);
});

test('can handle inactive widgets', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => fake()->uuid,
                'title' => 'Active Widget',
                'type' => 'stats_overview',
                'placement' => 'report_header',
                'configuration' => ['columnSpan' => '1'],
                'styling' => [],
                'sort_order' => 0,
                'is_active' => true,
            ],
            [
                'id' => fake()->uuid,
                'title' => 'Inactive Widget',
                'type' => 'chart',
                'placement' => 'report_header',
                'configuration' => ['columnSpan' => '2'],
                'styling' => [],
                'sort_order' => 1,
                'is_active' => false,
            ],
        ],
    ]);

    $allWidgets = $summary->getWidgets()->forPlacement('report_header');
    $activeWidgets = $summary->getActiveWidgetsForPlacement('report_header');

    expect($allWidgets)->toHaveCount(2)
        ->and($activeWidgets)->toHaveCount(1)
        ->and($activeWidgets->first()->title)->toBe('Active Widget');
});

test('widget collection handles empty arrays correctly', function () {
    $widgets = WidgetCollectionData::fromArray([]);

    expect($widgets->isEmpty())->toBeTrue()
        ->and($widgets->count())->toBe(0)
        ->and($widgets->forPlacement('report_header'))->toHaveCount(0)
        ->and($widgets->active())->toHaveCount(0);
});

test('can test widget sorting by sort order', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'widget-3',
                'title' => 'Third Widget',
                'type' => 'stats_overview',
                'placement' => 'report_header',
                'configuration' => ['columnSpan' => '1'],
                'styling' => [],
                'sort_order' => 3,
                'is_active' => true,
            ],
            [
                'id' => 'widget-1',
                'title' => 'First Widget',
                'type' => 'chart',
                'placement' => 'report_header',
                'configuration' => ['columnSpan' => '2'],
                'styling' => [],
                'sort_order' => 1,
                'is_active' => true,
            ],
            [
                'id' => 'widget-2',
                'title' => 'Second Widget',
                'type' => 'stats_overview',
                'placement' => 'report_header',
                'configuration' => ['columnSpan' => '1'],
                'styling' => [],
                'sort_order' => 2,
                'is_active' => true,
            ],
        ],
    ]);

    $sortedWidgets = $summary->getActiveWidgetsForPlacement('report_header');

    expect($sortedWidgets)->toHaveCount(3)
        ->and($sortedWidgets->first()->title)->toBe('First Widget')
        ->and($sortedWidgets->skip(1)->first()->title)->toBe('Second Widget')
        ->and($sortedWidgets->last()->title)->toBe('Third Widget');
});

test('widget data validates required fields', function () {
    $widgetData = WidgetData::fromArray([
        'title' => 'Test Widget',
        'type' => 'stats_overview',
        'placement' => 'report_header',
    ]);

    expect($widgetData->id)->not->toBeEmpty()
        ->and($widgetData->title)->toBe('Test Widget')
        ->and($widgetData->type)->toBe(WidgetType::STATS_OVERVIEW)
        ->and($widgetData->placement)->toBe('report_header')
        ->and($widgetData->isActive)->toBeTrue()
        ->and($widgetData->sortOrder)->toBe(0);
});

test('widget title visibility is automatic based on content', function () {
    // Test that widgets automatically hide title when empty
    $widgetWithTitle = WidgetData::fromArray([
        'id' => 'test-widget',
        'title' => 'My Widget Title',
        'type' => 'chart',
        'placement' => 'report_header',
    ]);

    $widgetWithoutTitle = WidgetData::fromArray([
        'id' => 'test-widget-2',
        'title' => '',
        'type' => 'chart',
        'placement' => 'report_header',
    ]);

    expect($widgetWithTitle->title)->toBe('My Widget Title');
    expect($widgetWithoutTitle->title)->toBe('');
});

test('cache duration configuration works', function () {
    $hints = new ProcessingHintsData(cacheTtl: 1800);

    expect($hints->cacheTtl)->toBe(1800);
    expect($hints->getFormattedDuration())->toBe('30 minutes');
});

test('widget delete functionality exists', function () {
    expect(method_exists(SummaryRelationManager::class, 'deleteSummary'))->toBeTrue();
});

test('stat widget configuration data supports grouped rows mode', function () {
    $configWithGroupedRows = StatWidgetConfigurationData::from([
        'stats' => [],
        'show_grouped_rows_as_stats' => true,
        'grouping_label_column' => 'status',
        'value_aggregation_id' => 'sum_of_total',
    ]);

    expect($configWithGroupedRows->showGroupedRowsAsStats)->toBeTrue()
        ->and($configWithGroupedRows->groupingLabelColumn)->toBe('status')
        ->and($configWithGroupedRows->valueAggregationId)->toBe('sum_of_total')
        ->and($configWithGroupedRows->isGroupedRowsMode())->toBeTrue();

    $configWithoutGroupedRows = StatWidgetConfigurationData::from([
        'stats' => [
            ['id' => 'stat_1', 'label' => 'Total', 'source_column' => 'amount', 'aggregation_function' => 'sum'],
        ],
        'show_grouped_rows_as_stats' => false,
    ]);

    expect($configWithoutGroupedRows->showGroupedRowsAsStats)->toBeFalse()
        ->and($configWithoutGroupedRows->isGroupedRowsMode())->toBeFalse()
        ->and($configWithoutGroupedRows->hasStats())->toBeTrue();
});

test('grouped rows mode requires both label column and aggregation id', function () {
    // Missing both
    $configMissingBoth = StatWidgetConfigurationData::from([
        'stats' => [],
        'show_grouped_rows_as_stats' => true,
    ]);
    expect($configMissingBoth->isGroupedRowsMode())->toBeFalse();

    // Missing aggregation id
    $configMissingAggregation = StatWidgetConfigurationData::from([
        'stats' => [],
        'show_grouped_rows_as_stats' => true,
        'grouping_label_column' => 'status',
    ]);
    expect($configMissingAggregation->isGroupedRowsMode())->toBeFalse();

    // Missing label column
    $configMissingLabel = StatWidgetConfigurationData::from([
        'stats' => [],
        'show_grouped_rows_as_stats' => true,
        'value_aggregation_id' => 'sum_of_total',
    ]);
    expect($configMissingLabel->isGroupedRowsMode())->toBeFalse();

    // Toggle off disables grouped rows mode
    $configToggleOff = StatWidgetConfigurationData::from([
        'stats' => [],
        'show_grouped_rows_as_stats' => false,
        'grouping_label_column' => 'status',
        'value_aggregation_id' => 'sum_of_total',
    ]);
    expect($configToggleOff->isGroupedRowsMode())->toBeFalse();
});
