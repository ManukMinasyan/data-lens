<?php

declare(strict_types=1);

use App\Models\Team;
use App\Models\User;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\CacheManager;

describe('CustomReport Cache Invalidation', function () {
    beforeEach(function () {
        config(['data-lens.cache.force_in_local' => true]);
        config(['data-lens.cache.enabled' => true]);

        $this->report = CustomReport::factory()->create([
            'name' => 'Test Report',
            'data_model' => User::class,
            'filters' => [],
        ]);

        $this->summary1 = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'name' => 'Summary 1',
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [],
            ],
            'cache_enabled' => true,
        ]);

        $this->summary2 = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'name' => 'Summary 2',
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [],
            ],
            'cache_enabled' => true,
        ]);

        $this->summary1->update([
            'cached_data' => [
                'record_count' => 10,
                'cache_key' => "summary_{$this->summary1->id}_data",
                'ttl_seconds' => 3600,
                'generated_at' => now()->toISOString(),
            ],
            'cached_at' => now(),
        ]);

        $this->summary2->update([
            'cached_data' => [
                'record_count' => 20,
                'cache_key' => "summary_{$this->summary2->id}_data",
                'ttl_seconds' => 3600,
                'generated_at' => now()->toISOString(),
            ],
            'cached_at' => now(),
        ]);

        CacheManager::putWithReportTags(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$this->summary1->id}_data",
            ['data' => 'test1'],
            $this->report->id,
            $this->summary1->id
        );

        CacheManager::putWithReportTags(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$this->summary2->id}_data",
            ['data' => 'test2'],
            $this->report->id,
            $this->summary2->id
        );
    });

    test('clears all summary caches when report filters are updated', function () {
        expect($this->summary1->fresh()->cached_data)->not->toBeNull();
        expect($this->summary2->fresh()->cached_data)->not->toBeNull();

        $this->report->update([
            'filters' => [
                ['field' => 'email', 'operator' => 'contains', 'value' => 'test'],
            ],
        ]);

        expect($this->summary1->fresh()->cached_data)->toBeNull();
        expect($this->summary2->fresh()->cached_data)->toBeNull();
        expect($this->summary1->fresh()->cached_at)->toBeNull();
        expect($this->summary2->fresh()->cached_at)->toBeNull();
    });

    test('clears all summary caches when report columns are updated', function () {
        expect($this->summary1->fresh()->cached_data)->not->toBeNull();
        expect($this->summary2->fresh()->cached_data)->not->toBeNull();

        $this->report->update([
            'columns' => [
                ['field' => 'name', 'label' => 'Name'],
                ['field' => 'email', 'label' => 'Email'],
            ],
        ]);

        expect($this->summary1->fresh()->cached_data)->toBeNull();
        expect($this->summary2->fresh()->cached_data)->toBeNull();
    });

    test('clears all summary caches when report data model is changed', function () {
        expect($this->summary1->fresh()->cached_data)->not->toBeNull();
        expect($this->summary2->fresh()->cached_data)->not->toBeNull();

        $this->report->update([
            'data_model' => Team::class,
        ]);

        expect($this->summary1->fresh()->cached_data)->toBeNull();
        expect($this->summary2->fresh()->cached_data)->toBeNull();
    });

    test('does not clear summary caches when non-cache-affecting fields are updated', function () {
        expect($this->summary1->fresh()->cached_data)->not->toBeNull();
        expect($this->summary2->fresh()->cached_data)->not->toBeNull();

        $this->report->update([
            'name' => 'Updated Report Name',
        ]);

        expect($this->summary1->fresh()->cached_data)->not->toBeNull();
        expect($this->summary2->fresh()->cached_data)->not->toBeNull();
    });

    test('clears report-level cache when filters are updated', function () {
        CacheManager::putWithReportTags(
            CacheManager::TYPE_REPORT_DATA,
            "report_{$this->report->id}_results",
            ['results' => 'test'],
            $this->report->id
        );

        $this->report->update([
            'filters' => [
                ['field' => 'status', 'operator' => 'equals', 'value' => 'active'],
            ],
        ]);

        $cached = CacheManager::get(
            CacheManager::TYPE_REPORT_DATA,
            "report_{$this->report->id}_results"
        );
        expect($cached)->toBeNull();
    });

    test('widgets receive fresh data after filter updates', function () {
        $this->report->update([
            'filters' => [
                ['field' => 'active', 'operator' => 'equals', 'value' => true],
            ],
        ]);

        $cachedData1 = CacheManager::get(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$this->summary1->id}_data"
        );
        expect($cachedData1)->toBeNull();

        $cachedData2 = CacheManager::get(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$this->summary2->id}_data"
        );
        expect($cachedData2)->toBeNull();
    });

    test('handles reports with no summaries gracefully', function () {
        $reportWithoutSummaries = CustomReport::factory()->create([
            'name' => 'Report Without Summaries',
            'data_model' => User::class,
            'filters' => [],
        ]);

        $reportWithoutSummaries->update([
            'filters' => [
                ['field' => 'email', 'operator' => 'contains', 'value' => 'test'],
            ],
        ]);
    })->throwsNoExceptions();

    test('clears cache for multiple summaries with widgets', function () {
        $summary3 = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'name' => 'Summary 3',
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [],
            ],
            'cache_enabled' => true,
            'widget_configurations' => [
                [
                    'id' => 'widget-1',
                    'type' => 'chart',
                    'title' => 'Widget 1',
                ],
                [
                    'id' => 'widget-2',
                    'type' => 'stats',
                    'title' => 'Widget 2',
                ],
            ],
        ]);

        $summary3->update([
            'cached_data' => [
                'record_count' => 30,
                'cache_key' => "summary_{$summary3->id}_data",
                'ttl_seconds' => 3600,
                'generated_at' => now()->toISOString(),
            ],
            'cached_at' => now(),
        ]);

        CacheManager::putWithReportTags(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$summary3->id}_data",
            ['data' => 'test3'],
            $this->report->id,
            $summary3->id
        );

        expect($this->summary1->fresh()->cached_data)->not->toBeNull();
        expect($this->summary2->fresh()->cached_data)->not->toBeNull();
        expect($summary3->fresh()->cached_data)->not->toBeNull();

        $this->report->update([
            'filters' => [
                ['field' => 'type', 'operator' => 'in', 'value' => ['admin', 'user']],
            ],
        ]);

        expect($this->summary1->fresh()->cached_data)->toBeNull();
        expect($this->summary2->fresh()->cached_data)->toBeNull();
        expect($summary3->fresh()->cached_data)->toBeNull();

        $cachedData1 = CacheManager::get(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$this->summary1->id}_data"
        );
        expect($cachedData1)->toBeNull();

        $cachedData2 = CacheManager::get(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$this->summary2->id}_data"
        );
        expect($cachedData2)->toBeNull();

        $cachedData3 = CacheManager::get(
            CacheManager::TYPE_SUMMARY_DATA,
            "summary_{$summary3->id}_data"
        );
        expect($cachedData3)->toBeNull();
    });
});
