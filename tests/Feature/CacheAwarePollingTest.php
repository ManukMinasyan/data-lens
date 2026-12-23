<?php

declare(strict_types=1);

use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Widgets\ChartWidget;
use Padmission\DataLens\Widgets\StatsOverviewWidget;

describe('Cache-Aware Polling', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->report = CustomReport::factory()->create([
            'creator_id' => $this->user->id,
        ]);
    });

    test('widget respects cache TTL for polling interval', function () {
        $cacheTtl = 3600; // 1 hour cache

        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [
                    [
                        'id' => 'count_of_id',
                        'source_column' => 'id',
                        'function' => 'count',
                        'label' => 'Total Count',
                    ],
                ],
                'processing_hints' => [
                    'cache_ttl' => $cacheTtl,
                ],
            ],
            'widget_configurations' => [
                [
                    'id' => 'widget_1',
                    'title' => 'Test Widget',
                    'type' => 'stats_overview',
                    'placement' => 'report_header',
                    'configuration' => [
                        'refreshInterval' => $cacheTtl, // Polling interval equals cache TTL
                        'columnSpan' => '2',
                    ],
                    'styling' => [],
                    'sort_order' => 0,
                    'is_active' => true,
                ],
            ],
        ]);

        $widget = new StatsOverviewWidget;
        $widget->summaryId = $summary->id;
        $widget->widgetConfig = $summary->widget_configurations[0];

        $pollingInterval = $widget->getPollingInterval();

        expect($pollingInterval)->toBe("{$cacheTtl}s");
    });

    test('widget polling interval can be longer than cache TTL', function () {
        $cacheTtl = 300; // 5 minutes cache
        $pollingInterval = 600; // 10 minutes polling

        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [
                    [
                        'id' => 'count_of_id',
                        'source_column' => 'id',
                        'function' => 'count',
                        'label' => 'Total Count',
                    ],
                ],
                'processing_hints' => [
                    'cache_ttl' => $cacheTtl,
                ],
            ],
            'widget_configurations' => [
                [
                    'id' => 'widget_1',
                    'title' => 'Test Widget',
                    'type' => 'chart',
                    'placement' => 'report_header',
                    'configuration' => [
                        'refreshInterval' => $pollingInterval,
                        'chartType' => 'bar',
                    ],
                    'styling' => [],
                    'sort_order' => 0,
                    'is_active' => true,
                ],
            ],
        ]);

        $widget = new ChartWidget;
        $widget->summaryId = $summary->id;
        $widget->widgetConfig = $summary->widget_configurations[0];

        $actualPollingInterval = $widget->getPollingInterval();

        expect($actualPollingInterval)->toBe("{$pollingInterval}s");
    });

    test('widget polling disabled when set to never', function () {
        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [
                    [
                        'id' => 'count_of_id',
                        'source_column' => 'id',
                        'function' => 'count',
                        'label' => 'Total Count',
                    ],
                ],
                'processing_hints' => [
                    'cache_ttl' => 3600,
                ],
            ],
            'widget_configurations' => [
                [
                    'id' => 'widget_1',
                    'title' => 'Test Widget',
                    'type' => 'chart',
                    'placement' => 'report_header',
                    'configuration' => [
                        'refreshInterval' => null, // Never refresh
                        'chartType' => 'bar',
                    ],
                    'styling' => [],
                    'sort_order' => 0,
                    'is_active' => true,
                ],
            ],
        ]);

        $widget = new ChartWidget;
        $widget->summaryId = $summary->id;
        $widget->widgetConfig = $summary->widget_configurations[0];

        $pollingInterval = $widget->getPollingInterval();

        expect($pollingInterval)->toBeNull();
    });

    test('widget polling works with custom intervals', function () {
        $customInterval = 7200; // 2 hours custom interval
        $cacheTtl = 3600; // 1 hour cache

        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [
                    [
                        'id' => 'count_of_id',
                        'source_column' => 'id',
                        'function' => 'count',
                        'label' => 'Total Count',
                    ],
                ],
                'processing_hints' => [
                    'cache_ttl' => $cacheTtl,
                ],
            ],
            'widget_configurations' => [
                [
                    'id' => 'widget_1',
                    'title' => 'Test Widget',
                    'type' => 'stats_overview',
                    'placement' => 'report_header',
                    'configuration' => [
                        'custom_options' => [
                            'stat_configuration' => [
                                'refresh_interval' => $customInterval,
                                'column_span' => '2',
                                'stats' => [],
                            ],
                        ],
                    ],
                    'styling' => [],
                    'sort_order' => 0,
                    'is_active' => true,
                ],
            ],
        ]);

        $widget = new StatsOverviewWidget;
        $widget->summaryId = $summary->id;
        $widget->widgetConfig = $summary->widget_configurations[0];

        $pollingInterval = $widget->getPollingInterval();

        expect($pollingInterval)->toBe("{$customInterval}s")
            ->and($customInterval)->toBeGreaterThanOrEqual($cacheTtl);
    });

    test('widget polling handles cache disabled scenario', function () {
        $pollingInterval = 5; // Very short polling when cache is disabled

        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [
                    [
                        'id' => 'count_of_id',
                        'source_column' => 'id',
                        'function' => 'count',
                        'label' => 'Total Count',
                    ],
                ],
                'processing_hints' => [
                    'cache_ttl' => 0, // Cache disabled
                ],
            ],
            'widget_configurations' => [
                [
                    'id' => 'widget_1',
                    'title' => 'Test Widget',
                    'type' => 'chart',
                    'placement' => 'report_header',
                    'configuration' => [
                        'refreshInterval' => $pollingInterval,
                        'chartType' => 'bar',
                    ],
                    'styling' => [],
                    'sort_order' => 0,
                    'is_active' => true,
                ],
            ],
        ]);

        $widget = new ChartWidget;
        $widget->summaryId = $summary->id;
        $widget->widgetConfig = $summary->widget_configurations[0];

        $actualPollingInterval = $widget->getPollingInterval();

        expect($actualPollingInterval)->toBe("{$pollingInterval}s");
    });
});
