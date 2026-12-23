<?php

use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Services\WidgetService;
use Padmission\DataLens\Tests\Fixtures\Models\User;

test('widgets with summary placements do not appear on main report page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'summary_header_widget',
                'title' => 'Summary Header Widget',
                'type' => 'chart',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '2', 'chartType' => 'bar'],
                'styling' => ['colors' => []],
                'sort_order' => 0,
                'is_active' => true,
            ],
            [
                'id' => 'summary_footer_widget',
                'title' => 'Summary Footer Widget',
                'type' => 'stats_overview',
                'placement' => 'summary_footer',
                'configuration' => ['columnSpan' => '3'],
                'styling' => ['colors' => []],
                'sort_order' => 1,
                'is_active' => true,
            ],
        ],
    ]);

    $viewPage = new ViewCustomReport;
    $viewPage->mount($report->getRouteKey());

    $headerWidgets = $viewPage->getHeaderWidgets();
    $footerWidgets = $viewPage->getFooterWidgets();

    expect($headerWidgets)->toHaveCount(0)
        ->and($footerWidgets)->toHaveCount(0);
});

test('placement field includes all placement options', function () {
    $placements = WidgetService::getAvailablePlacements();

    expect($placements)->toHaveKey('report_header')
        ->and($placements)->toHaveKey('report_footer')
        ->and($placements)->toHaveKey('summary_header')
        ->and($placements)->toHaveKey('summary_footer')
        ->and($placements)->toHaveCount(4);
});

test('widget data handles new placement options correctly', function () {
    $summaryHeaderWidget = WidgetData::fromArray([
        'id' => 'test_widget_1',
        'title' => 'Summary Header Widget',
        'type' => 'chart',
        'placement' => 'summary_header',
        'configuration' => ['chartType' => 'bar', 'columnSpan' => '2'],
        'styling' => ['colors' => []],
    ]);

    $summaryFooterWidget = WidgetData::fromArray([
        'id' => 'test_widget_2',
        'title' => 'Summary Footer Widget',
        'type' => 'stats_overview',
        'placement' => 'summary_footer',
        'configuration' => ['columnSpan' => 'full'],
        'styling' => ['colors' => []],
    ]);

    expect($summaryHeaderWidget->placement)->toBe('summary_header')
        ->and($summaryHeaderWidget->type)->toBe(WidgetType::CHART)
        ->and($summaryFooterWidget->placement)->toBe('summary_footer')
        ->and($summaryFooterWidget->type)->toBe(WidgetType::STATS_OVERVIEW);
});

test('widget service correctly filters summary widgets by position', function () {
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
                'configuration' => ['columnSpan' => '2', 'chartType' => 'line'],
                'styling' => ['colors' => []],
                'sort_order' => 1,
                'is_active' => true,
            ],
            [
                'id' => 'summary_footer_widget',
                'title' => 'Summary Footer Widget',
                'type' => 'chart',
                'placement' => 'summary_footer',
                'configuration' => ['columnSpan' => 'full', 'chartType' => 'pie'],
                'styling' => ['colors' => []],
                'sort_order' => 2,
                'is_active' => true,
            ],
        ],
    ]);

    $mainHeaderWidgets = WidgetService::filterWidgetsByPlacements($summary, ['report_header']);
    $summaryHeaderWidgets = WidgetService::filterWidgetsByPlacements($summary, ['summary_header']);
    $summaryFooterWidgets = WidgetService::filterWidgetsByPlacements($summary, ['summary_footer']);

    expect($mainHeaderWidgets)->toHaveCount(1)
        ->and($summaryHeaderWidgets)->toHaveCount(1)
        ->and($summaryFooterWidgets)->toHaveCount(1);
});
