<?php

use Filament\Schemas\Components\Grid;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Services\WidgetService;
use Padmission\DataLens\Tests\Fixtures\Models\User;

test('widget column spans are applied correctly in summary tabs', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    // Create widgets with different column spans in summary header
    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'quarter_widget',
                'title' => 'Quarter Width Widget',
                'type' => 'chart',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '1', 'chartType' => 'bar'], // Quarter width
                'styling' => ['colors' => []],
                'sort_order' => 0,
                'is_active' => true,
            ],
            [
                'id' => 'half_widget',
                'title' => 'Half Width Widget',
                'type' => 'stats_overview',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '2'], // Half width
                'styling' => ['colors' => []],
                'sort_order' => 1,
                'is_active' => true,
            ],
            [
                'id' => 'full_widget',
                'title' => 'Full Width Widget',
                'type' => 'chart',
                'placement' => 'summary_footer',
                'configuration' => ['columnSpan' => 'full', 'chartType' => 'line'], // Full width
                'styling' => ['colors' => []],
                'sort_order' => 2,
                'is_active' => true,
            ],
        ],
    ]);

    $headerComponents = WidgetService::filterWidgetsAsComponents($summary, ['summary_header']);
    $footerComponents = WidgetService::filterWidgetsAsComponents($summary, ['summary_footer']);

    expect($headerComponents)->toHaveCount(2) // Quarter and half widgets
        ->and($footerComponents)->toHaveCount(1); // Full widget

    // Get widget configurations directly from the summary to map titles to expected spans
    $widgetConfigs = collect($summary->widget_configurations);

    // Create a map of titles to expected column spans
    $expectedSpans = [
        'Quarter Width Widget' => 3,   // Quarter = 3/12
        'Half Width Widget' => 6,       // Half = 6/12
        'Full Width Widget' => 12,      // Full = 12/12
    ];

    // Build maps of widget configs by title for each placement
    $headerWidgetsByTitle = $widgetConfigs
        ->filter(fn ($config) => $config['placement'] === 'summary_header')
        ->keyBy('title');
    $footerWidgetsByTitle = $widgetConfigs
        ->filter(fn ($config) => $config['placement'] === 'summary_footer')
        ->keyBy('title');

    // Verify that components exist for each expected widget and have correct column spans
    // Since we can't rely on component ordering, we verify the count matches
    $headerSpans = collect($headerComponents)->map(fn ($c) => $c->getColumnSpan()['lg'])->sort()->values();
    $footerSpans = collect($footerComponents)->map(fn ($c) => $c->getColumnSpan()['lg'])->sort()->values();

    // Check that we have the expected column spans in header (3 and 6)
    expect($headerSpans->toArray())->toBe([3, 6])
        // Check that we have the expected column span in footer (12)
        ->and($footerSpans->toArray())->toBe([12]);
});

test('widget column spans default to half width when not specified', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'default_widget',
                'title' => 'Default Width Widget',
                'type' => 'chart',
                'placement' => 'summary_header',
                'configuration' => ['chartType' => 'bar'], // No columnSpan specified
                'styling' => ['colors' => []],
                'sort_order' => 0,
                'is_active' => true,
            ],
        ],
    ]);

    $components = WidgetService::filterWidgetsAsComponents($summary, ['summary_header']);

    expect($components)->toHaveCount(1)
        ->and($components[0]->getColumnSpan()['lg'])->toBe(6); // Default to half width
});

test('summary relation manager creates proper grids for header and footer', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'widget_configurations' => [
            [
                'id' => 'header_widget',
                'title' => 'Header Widget',
                'type' => 'stats_overview',
                'placement' => 'summary_header',
                'configuration' => ['columnSpan' => '2'],
                'styling' => ['colors' => []],
                'sort_order' => 0,
                'is_active' => true,
            ],
            [
                'id' => 'footer_widget',
                'title' => 'Footer Widget',
                'type' => 'chart',
                'placement' => 'summary_footer',
                'configuration' => ['columnSpan' => 'full', 'chartType' => 'pie'],
                'styling' => ['colors' => []],
                'sort_order' => 1,
                'is_active' => true,
            ],
        ],
    ]);

    $relationManager = new SummaryRelationManager;
    $relationManager->summaryRecord = $summary;

    $headerGrid = $relationManager->createSummaryWidgetGrid('header');
    $footerGrid = $relationManager->createSummaryWidgetGrid('footer');

    expect($headerGrid)->not->toBeNull()
        ->and($headerGrid)->toBeInstanceOf(Grid::class)
        ->and($footerGrid)->not->toBeNull()
        ->and($footerGrid)->toBeInstanceOf(Grid::class);
});
