<?php

use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\WidgetService;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Widgets\ChartWidget;
use Padmission\DataLens\Widgets\StatsOverviewWidget;

test('widget service provides all available placements', function () {
    $placements = WidgetService::getAvailablePlacements();

    expect($placements)->toHaveKey('report_header')
        ->and($placements)->toHaveKey('report_footer')
        ->and($placements)->toHaveKey('summary_header')
        ->and($placements)->toHaveKey('summary_footer')
        ->and($placements)->toHaveCount(4);
});

test('widget service correctly identifies widget class from type', function () {
    expect(WidgetService::getWidgetClassFromType('chart'))->toBe(ChartWidget::class)
        ->and(WidgetService::getWidgetClassFromType('stats_overview'))->toBe(StatsOverviewWidget::class)
        ->and(WidgetService::getWidgetClassFromType('unknown'))->toBe(StatsOverviewWidget::class);
});

test('widget service calculates column spans correctly', function () {
    $quarterWidget = WidgetData::fromArray([
        'id' => 'test',
        'title' => 'Test',
        'type' => 'chart',
        'placement' => 'summary_header',
        'configuration' => ['columnSpan' => '1'],
    ]);

    $halfWidget = WidgetData::fromArray([
        'id' => 'test2',
        'title' => 'Test2',
        'type' => 'chart',
        'placement' => 'summary_header',
        'configuration' => ['columnSpan' => '2'],
    ]);

    $fullWidget = WidgetData::fromArray([
        'id' => 'test3',
        'title' => 'Test3',
        'type' => 'chart',
        'placement' => 'summary_header',
        'configuration' => ['columnSpan' => 'full'],
    ]);

    expect(WidgetService::calculateColumnSpan($quarterWidget))->toBe(3)
        ->and(WidgetService::calculateColumnSpan($halfWidget))->toBe(6)
        ->and(WidgetService::calculateColumnSpan($fullWidget))->toBe(12);
});

test('widget service distinguishes between main page and summary placements', function () {
    expect(WidgetService::isMainPagePlacement('report_header'))->toBeTrue()
        ->and(WidgetService::isMainPagePlacement('report_footer'))->toBeTrue()
        ->and(WidgetService::isMainPagePlacement('summary_header'))->toBeFalse()
        ->and(WidgetService::isMainPagePlacement('summary_footer'))->toBeFalse()
        ->and(WidgetService::isSummaryPlacement('summary_header'))->toBeTrue()
        ->and(WidgetService::isSummaryPlacement('summary_footer'))->toBeTrue()
        ->and(WidgetService::isSummaryPlacement('report_header'))->toBeFalse()
        ->and(WidgetService::isSummaryPlacement('report_footer'))->toBeFalse();
});

test('widget service filters widgets by placements correctly', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'main_header_widget',
                'title' => 'Main Header Widget',
                'type' => 'stats_overview',
                'placement' => 'report_header',
                'configuration' => ['columnSpan' => '2'],
                'styling' => ['colors' => []],
                'sort_order' => 0,
                'is_active' => true,
            ],
            [
                'id' => 'summary_header_widget',
                'title' => 'Summary Header Widget',
                'type' => 'chart',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '3', 'chartType' => 'bar'],
                'styling' => ['colors' => []],
                'sort_order' => 1,
                'is_active' => true,
            ],
            [
                'id' => 'summary_footer_widget',
                'title' => 'Summary Footer Widget',
                'type' => 'chart',
                'placement' => 'summary_footer',
                'configuration' => ['columnSpan' => 'full', 'chartType' => 'line'],
                'styling' => ['colors' => []],
                'sort_order' => 2,
                'is_active' => true,
            ],
        ],
    ]);

    $mainPageWidgets = WidgetService::filterWidgetsByPlacements($summary, ['report_header']);
    $summaryHeaderWidgets = WidgetService::filterWidgetsByPlacements($summary, ['summary_header']);
    $summaryFooterWidgets = WidgetService::filterWidgetsByPlacements($summary, ['summary_footer']);
    $allSummaryWidgets = WidgetService::filterWidgetsByPlacements($summary, ['summary_header', 'summary_footer']);

    expect($mainPageWidgets)->toHaveCount(1)
        ->and($summaryHeaderWidgets)->toHaveCount(1)
        ->and($summaryFooterWidgets)->toHaveCount(1)
        ->and($allSummaryWidgets)->toHaveCount(2);
});

test('widget service creates livewire components with correct properties', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'test_widget',
                'title' => 'Test Widget',
                'type' => 'chart',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '3', 'chartType' => 'doughnut'],
                'styling' => ['colors' => []],
                'sort_order' => 0,
                'is_active' => true,
            ],
        ],
    ]);

    $components = WidgetService::filterWidgetsAsComponents($summary, ['summary_header']);

    expect($components)->toHaveCount(1)
        ->and($components[0])->toBeInstanceOf(Livewire::class);

    // Handle different possible column span return formats
    $columnSpan = $components[0]->getColumnSpan();

    // Normalize to get the actual span value
    $actualSpan = match (true) {
        is_int($columnSpan) => $columnSpan,
        is_array($columnSpan) && isset($columnSpan['lg']) => $columnSpan['lg'],
        is_array($columnSpan) && isset($columnSpan['default']) => $columnSpan['default'],
        is_array($columnSpan) && count($columnSpan) === 1 => reset($columnSpan),
        default => null
    };

    expect($actualSpan)->toBe(9); // 3/4 width = 9 columns
});

test('widget service creates proper grid with components', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'widget1',
                'title' => 'Widget 1',
                'type' => 'stats_overview',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '2'],
                'styling' => ['colors' => []],
                'sort_order' => 0,
                'is_active' => true,
            ],
            [
                'id' => 'widget2',
                'title' => 'Widget 2',
                'type' => 'chart',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '2', 'chartType' => 'pie'],
                'styling' => ['colors' => []],
                'sort_order' => 1,
                'is_active' => true,
            ],
        ],
    ]);

    $components = WidgetService::filterWidgetsAsComponents($summary, ['summary_header']);
    $grid = WidgetService::createWidgetGrid($components);

    expect($grid)->not->toBeNull()
        ->and($grid)->toBeInstanceOf(Grid::class);
});
