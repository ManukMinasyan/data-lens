<?php

use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\Data\Widgets\WidgetStylingData;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Widgets\ChartWidget;

test('chart widget uses default colors for aggregations when no custom colors', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->withBasicWidgets()->create([
        'custom_report_id' => $report->id,
    ]);

    // Test widget with no custom styling
    $widget = new ChartWidget;
    $widget->summaryId = $summary->id;
    $widget->widgetId = 'test_widget';
    $widget->widgetConfig = [];

    // Test default colors for different aggregation IDs
    $color1 = $widget->getColorForAggregation('sum_of_amount', 0);
    $color2 = $widget->getColorForAggregation('count_of_orders', 1);
    $color3 = $widget->getColorForAggregation('avg_of_price', 2);

    // Colors should be valid RGB strings and different from each other
    expect($color1)->toStartWith('rgb(')
        ->and($color2)->toStartWith('rgb(')
        ->and($color3)->toStartWith('rgb(')
        ->and($color1)->not->toBe($color2)
        ->and($color2)->not->toBe($color3);
});

test('widget styling data provides custom colors when configured with aggregation IDs', function () {
    $colorMap = [
        'sum_of_amount' => '#ff0000', // Red
        'count_of_orders' => '#00ff00', // Green
        'avg_of_price' => '#0000ff', // Blue
    ];

    $styling = new WidgetStylingData(colorMap: $colorMap);

    expect($styling->hasCustomColors())->toBeTrue()
        ->and($styling->getColorForAggregation('sum_of_amount'))->toBe('#ff0000')
        ->and($styling->getColorForAggregation('count_of_orders'))->toBe('#00ff00')
        ->and($styling->getColorForAggregation('avg_of_price'))->toBe('#0000ff');
});

test('widget styling data returns null for unknown aggregation IDs', function () {
    $styling = WidgetStylingData::defaults();

    expect($styling->hasCustomColors())->toBeFalse()
        ->and($styling->getColorForAggregation('unknown_aggregation'))->toBeNull();
});

test('widget data correctly maps custom colors from form data', function () {
    $formData = [
        'id' => 'test_widget',
        'title' => 'Test Widget',
        'type' => 'chart',
        'placement' => 'report_header',
        'custom_colors_with_labels' => [
            ['data_series_id' => 'sum_of_amount', 'color' => '#ff0000'],
            ['data_series_id' => 'count_of_orders', 'color' => '#00ff00'],
            ['data_series_id' => 'avg_of_price', 'color' => '#0000ff'],
        ],
    ];

    $widget = WidgetData::fromArray($formData);

    expect($widget->styling->hasCustomColors())->toBeTrue()
        ->and($widget->styling->getColorForAggregation('sum_of_amount'))->toBe('#ff0000')
        ->and($widget->styling->getColorForAggregation('count_of_orders'))->toBe('#00ff00')
        ->and($widget->styling->getColorForAggregation('avg_of_price'))->toBe('#0000ff');
});

test('chart widget uses custom colors when available in widget configuration', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
    ]);

    $widgetConfig = [
        'id' => 'test_widget',
        'title' => 'Test Chart',
        'type' => 'chart',
        'placement' => 'report_header',
        'custom_colors_with_labels' => [
            ['data_series_id' => 'sum_of_amount', 'color' => 'rgb(255, 0, 0)'],
            ['data_series_id' => 'count_of_orders', 'color' => 'rgb(0, 255, 0)'],
            ['data_series_id' => 'avg_of_price', 'color' => 'rgb(0, 0, 255)'],
        ],
    ];

    $widget = new ChartWidget;
    $widget->summaryId = $summary->id;
    $widget->widgetId = 'test_widget';
    $widget->widgetConfig = $widgetConfig;

    $sumColor = $widget->getColorForAggregation('sum_of_amount', 0);
    $countColor = $widget->getColorForAggregation('count_of_orders', 1);
    $avgColor = $widget->getColorForAggregation('avg_of_price', 2);

    expect($sumColor)->toBe('rgb(255, 0, 0)')
        ->and($countColor)->toBe('rgb(0, 255, 0)')
        ->and($avgColor)->toBe('rgb(0, 0, 255)');
});

test('chart widget provides different default colors for different aggregations', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
    ]);

    $widget = new ChartWidget;
    $widget->summaryId = $summary->id;
    $widget->widgetId = 'test_widget';
    $widget->widgetConfig = [];

    // Test that we get different colors for different aggregation IDs
    $color1 = $widget->getColorForAggregation('sum_of_amount', 0);
    $color2 = $widget->getColorForAggregation('count_of_orders', 1);
    $color3 = $widget->getColorForAggregation('avg_of_price', 2);

    expect($color1)->not->toBe($color2)
        ->and($color2)->not->toBe($color3)
        ->and($color1)->not->toBe($color3);
});

test('color configuration works for both chart and stats widgets', function () {
    $colorMap = [
        'sum_of_amount' => '#ff0000',
        'count_of_orders' => '#00ff00',
    ];

    $styling = new WidgetStylingData(colorMap: $colorMap);

    expect($styling->hasCustomColors())->toBeTrue()
        ->and($styling->getColorForAggregation('sum_of_amount'))->toBe('#ff0000')
        ->and($styling->getColorForAggregation('count_of_orders'))->toBe('#00ff00')
        ->and($styling->getColorForAggregation('nonexistent'))->toBeNull();
});
