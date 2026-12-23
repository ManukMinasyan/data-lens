<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Observers\CacheInvalidationObserver;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Support\SilentFlushFailureStore;

describe('tagged store flush resilience', function () {
    beforeEach(function () {
        Cache::extend(
            'silent-flush-failure',
            fn () => Cache::repository(new SilentFlushFailureStore)
        );

        config()->set('cache.stores.silent-flush-failure', ['driver' => 'silent-flush-failure']);
        config()->set('cache.default', 'silent-flush-failure');
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);

        Cache::purge('silent-flush-failure');
    });

    afterEach(function () {
        config()->set('data-lens.cache.force_in_local', false);
        config()->set('data-lens.tenant_aware', false);
        config()->set('data-lens.cache.tenant_resolver', null);
        Carbon::setTestNow();
    });

    test('the store under test does support tags but its flush is a no-op', function () {
        $store = Cache::store();

        expect($store->supportsTags())->toBeTrue();

        $store->tags(['probe'])->put('key', 'value', 600);
        $store->tags(['probe'])->flush();

        expect($store->tags(['probe'])->get('key'))->toBe('value');
    });

    test('clearReportCache clears report data when the tagged flush silently fails', function () {
        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_REPORT_DATA,
            'report_9_data',
            'cached-rows',
            9,
            600
        );

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 9))
            ->toBe('cached-rows');

        CacheManager::clearReportCache(9);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 9))
            ->toBeNull();
    });

    test('clearSummaryCache clears summary data when the tagged flush silently fails', function () {
        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_SUMMARY_DATA,
            'summary_4_data',
            'cached-summary',
            9,
            600,
            4
        );

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, 'summary_4_data', 9, 4))
            ->toBe('cached-summary');

        CacheManager::clearSummaryCache(4);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, 'summary_4_data', 9, 4))
            ->toBeNull();
    });

    test('clearReportCaches clears both report and summary data in one pass', function () {
        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_REPORT_DATA,
            'report_9_data',
            'cached-rows',
            9,
            600
        );
        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_SUMMARY_DATA,
            'summary_4_data',
            'cached-summary',
            9,
            600,
            4
        );

        CacheManager::clearReportCaches([9], [4]);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 9))
            ->toBeNull();
        expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, 'summary_4_data', 9, 4))
            ->toBeNull();
    });

    test('forgetTaggedEntries still finds a custom-ttl entry after seven days', function () {
        Carbon::setTestNow('2026-01-01 00:00:00');

        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_REPORT_DATA,
            'report_9_long_ttl',
            'cached-rows',
            9,
            10 * 86400
        );

        Carbon::setTestNow('2026-01-08 12:00:00');

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_long_ttl', 9))
            ->toBe('cached-rows');

        CacheManager::clearReportCache(9);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_long_ttl', 9))
            ->toBeNull();
    });

    test('a write by one tenant reaches every tenant summary when the tagged flush silently fails', function () {
        config()->set('data-lens.tenant_aware', true);

        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => CustomReport::factory()->createSimple(['data_model' => Order::class])->id,
            'cache_enabled' => true,
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
            ],
        ]);

        [$tenantA, $tenantB] = Tenant::factory()->count(2)->create()->modelKeys();
        Order::factory()->count(2)->create(['tenant_id' => $tenantA]);
        Order::factory()->count(2)->create(['tenant_id' => $tenantB]);

        CacheInvalidationObserver::registerForDataLensModels();

        $totalFor = function (int $tenantId) use ($summary): int {
            config()->set('data-lens.cache.tenant_resolver', fn (): int => $tenantId);

            return (int) app(SummaryDataService::class)->getSummaryData($summary->fresh())->first()['total'];
        };

        expect($totalFor($tenantA))->toBe(2)
            ->and($totalFor($tenantB))->toBe(2);

        config()->set('data-lens.cache.tenant_resolver', fn (): int => $tenantB);
        Order::factory()->create(['tenant_id' => $tenantB]);

        expect($totalFor($tenantA))->toBe(2)
            ->and($totalFor($tenantB))->toBe(3);
    });

    test('an invalidation pass with nothing cached reads the registries in one batch and deletes nothing', function () {
        $store = Cache::store()->getStore();

        CacheManager::clearReportCaches([1, 2, 3], [4, 5, 6]);

        expect($store->calls)->toBe(['many' => 1, 'forget' => 0]);
    });

    test('a tagged flush that throws, as it does on predis, still clears the entry without failing the write', function () {
        Cache::store()->getStore()->flushThrows = true;

        CacheManager::putWithReportTagsAndCustomTtl(CacheManager::TYPE_SUMMARY_DATA, 'summary_4_data', 'cached-summary', 9, 600, 4);

        CacheManager::clearReportCaches([9], [4]);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, 'summary_4_data', 9, 4))->toBeNull();
    });

    test('an entry written while an invalidation forgets the registry stays tracked for the next one', function () {
        $store = Cache::store()->getStore();

        CacheManager::putWithReportTagsAndCustomTtl(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 'cached-rows', 9, 600);

        $store->onForget = function (string $key) use ($store): void {
            if (! str_ends_with($key, 'report_9_data')) {
                return;
            }

            $store->onForget = null;
            CacheManager::putWithReportTagsAndCustomTtl(CacheManager::TYPE_REPORT_DATA, 'report_9_late', 'late-rows', 9, 600);
        };

        CacheManager::clearReportCache(9);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_late', 9))->toBe('late-rows');

        CacheManager::clearReportCache(9);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_late', 9))->toBeNull();
    });

    test('a registry write that fails is attempted once', function () {
        $store = Cache::store()->getStore();
        $registryWrites = 0;

        $store->onPut = function (string $key) use (&$registryWrites): void {
            if (str_contains($key, 'tagged_entries_registry')) {
                $registryWrites++;

                throw new RuntimeException('registry write failed');
            }
        };

        expect(fn () => CacheManager::putWithReportTagsAndCustomTtl(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 'cached-rows', 9, 600))
            ->toThrow(RuntimeException::class, 'registry write failed')
            ->and($registryWrites)->toBe(1);
    });

    test('clearReportCache still clears other tenants when tagged flush silently fails', function () {
        config()->set('data-lens.tenant_aware', true);

        config()->set('data-lens.cache.tenant_resolver', fn () => '1');
        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_REPORT_DATA,
            'report_9_data',
            'tenant-1-rows',
            9,
            600
        );

        config()->set('data-lens.cache.tenant_resolver', fn () => '2');
        CacheManager::putWithReportTagsAndCustomTtl(
            CacheManager::TYPE_REPORT_DATA,
            'report_9_data',
            'tenant-2-rows',
            9,
            600
        );

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 9))
            ->toBe('tenant-2-rows');

        config()->set('data-lens.cache.tenant_resolver', fn () => '1');
        CacheManager::clearReportCache(9);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 9))
            ->toBeNull();

        config()->set('data-lens.cache.tenant_resolver', fn () => '2');
        expect(CacheManager::getWithReportTags(CacheManager::TYPE_REPORT_DATA, 'report_9_data', 9))
            ->toBeNull();
    });
});
