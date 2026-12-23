<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Observers\CacheInvalidationObserver;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ReportCacheInvalidation;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function () {
    config()->set('data-lens.cache.enabled', true);
    config()->set('data-lens.cache.force_in_local', true);
});

afterEach(function () {
    config()->set('data-lens.cache.force_in_local', false);
    config()->set('data-lens.tenant_aware', false);
    config()->set('data-lens.cache.tenant_resolver', null);
});

test('one invalidation pass uses two select queries and one bulk update regardless of report count', function () {
    foreach (range(1, 5) as $index) {
        $report = CustomReport::factory()->createSimple([
            'name' => "Order Report {$index}",
            'data_model' => Order::class,
        ]);

        CustomReportSummary::factory()->cached()->create([
            'custom_report_id' => $report->id,
        ]);
    }

    DB::enableQueryLog();

    app(ReportCacheInvalidation::class)->invalidateModelClass(Order::class);

    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    $selects = $queries->filter(
        fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'),
    );
    $updates = $queries->filter(
        fn (array $query): bool => str_starts_with(strtolower($query['query']), 'update'),
    );

    expect($queries)->toHaveCount(3)
        ->and($selects)->toHaveCount(2)
        ->and($updates)->toHaveCount(1)
        ->and(CustomReportSummary::query()->whereNotNull('cached_data')->count())->toBe(0)
        ->and(CustomReportSummary::query()->whereNotNull('cached_at')->count())->toBe(0);
});

test('summary cache columns are cleared even when the cache store is disabled', function () {
    config()->set('data-lens.cache.enabled', false);

    $report = CustomReport::factory()->createSimple([
        'name' => 'Order Report',
        'data_model' => Order::class,
    ]);

    CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
    ]);

    app(ReportCacheInvalidation::class)->invalidateModelClass(Order::class);

    expect(CustomReportSummary::query()->whereNotNull('cached_data')->count())->toBe(0)
        ->and(CustomReportSummary::query()->whereNotNull('cached_at')->count())->toBe(0);
});

test('the non-tagged store path clears the summary cache entry it tracks', function () {
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', storage_path('framework/testing/cache'));

    $report = CustomReport::factory()->createSimple([
        'name' => 'Order Report',
        'data_model' => Order::class,
    ]);

    $summary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
    ]);

    // Asserting on cached_data alone would pass even if the cache clear were a
    // no-op, because that column is nulled by a separate UPDATE. The key mirrors
    // the only production writer, SummaryDataService::cacheGeneratedData.
    $summaryKey = 'summary_' . $summary->id . '_data';
    CacheManager::putWithReportTagsAndCustomTtl(
        CacheManager::TYPE_SUMMARY_DATA,
        $summaryKey,
        ['warm'],
        $report->id,
        600,
        $summary->id,
    );

    expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, $summaryKey, $report->id, $summary->id))->toBe(['warm']);

    app(ReportCacheInvalidation::class)->invalidateModelClass(Order::class);

    expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, $summaryKey, $report->id, $summary->id))->toBeNull()
        ->and($summary->fresh()->cached_data)->toBeNull();
});

test('the non-tagged store path reads only the report and summary key registries', function () {
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', storage_path('framework/testing/cache'));

    foreach (range(1, 5) as $index) {
        $report = CustomReport::factory()->createSimple([
            'name' => "Order Report {$index}",
            'data_model' => Order::class,
        ]);

        CustomReportSummary::factory()->cached()->create([
            'custom_report_id' => $report->id,
        ]);
    }

    $registryReads = 0;
    $countRegistryRead = function (CacheHit | CacheMissed $event) use (&$registryReads): void {
        if (str_contains($event->key, 'cache_keys_registry')) {
            $registryReads++;
        }
    };

    Event::listen(CacheHit::class, $countRegistryRead);
    Event::listen(CacheMissed::class, $countRegistryRead);

    app(ReportCacheInvalidation::class)->invalidateModelClass(Order::class);

    expect($registryReads)->toBe(2);
});

test('saving a reported model clears its report summary caches through the registered observer', function () {
    $report = CustomReport::factory()->createSimple([
        'name' => 'Order Report',
        'data_model' => Order::class,
    ]);

    $summary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
    ]);

    CacheInvalidationObserver::registerForDataLensModels();

    Order::factory()->create();

    $summary->refresh();

    expect($summary->cached_data)->toBeNull()
        ->and($summary->cached_at)->toBeNull();
});

test('registering the observer runs no query, and the first write looks up the models with reports once', function () {
    $orders = Order::factory()->count(2)->create();
    $report = CustomReport::factory()->createSimple(['name' => 'Order Report', 'data_model' => Order::class]);
    $summary = CustomReportSummary::factory()->cached()->create(['custom_report_id' => $report->id]);
    $modelLookups = fn (): int => collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'select distinct'))->count();

    DB::enableQueryLog();
    CacheInvalidationObserver::registerForDataLensModels();
    expect(DB::getQueryLog())->toBeEmpty();

    User::factory()->create();
    expect($modelLookups())->toBe(1)
        ->and($summary->fresh()->cached_at)->not->toBeNull();

    $orders[0]->update(['status' => 'shipped']);
    $orders[1]->delete();
    expect($modelLookups())->toBe(1)
        ->and($summary->fresh()->cached_at)->toBeNull();
    DB::disableQueryLog();
});

test('a report scope active at the first write does not hide models from later writes', function () {
    $order = Order::factory()->create();
    $report = CustomReport::factory()->createSimple(['name' => 'Order Report', 'data_model' => Order::class]);
    $summary = CustomReportSummary::factory()->cached()->create(['custom_report_id' => $report->id]);
    CacheInvalidationObserver::registerForDataLensModels();

    CustomReport::addGlobalScope('nothing', fn (Builder $query) => $query->whereRaw('1 = 0'));
    User::factory()->create();
    CustomReport::addGlobalScope('nothing', fn (Builder $query) => $query);

    $order->update(['status' => 'shipped']);

    expect($summary->fresh()->cached_at)->toBeNull();
});

test('a rolled back report change does not hide its model from later writes', function () {
    $order = Order::factory()->create();
    $report = CustomReport::factory()->createSimple(['name' => 'Order Report', 'data_model' => Order::class]);
    $summary = CustomReportSummary::factory()->cached()->create(['custom_report_id' => $report->id]);
    CacheInvalidationObserver::registerForDataLensModels();

    DB::beginTransaction();
    CustomReport::query()->update(['data_model' => User::class]);
    User::factory()->create();
    DB::rollBack();

    $order->update(['status' => 'shipped']);

    expect($summary->fresh()->cached_at)->toBeNull();
});

test('writes in one transaction invalidate once and only after the commit', function () {
    $report = CustomReport::factory()->createSimple([
        'name' => 'Order Report',
        'data_model' => Order::class,
    ]);

    $summary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
    ]);

    $orders = Order::factory()->count(5)->create();

    Order::observe(CacheInvalidationObserver::class);

    DB::enableQueryLog();

    DB::transaction(function () use ($orders, $summary): void {
        $orders->each(fn (Order $order) => $order->update(['status' => 'shipped']));

        expect($summary->fresh()->cached_at)->not->toBeNull();
    });

    $reportLookups = collect(DB::getQueryLog())->filter(
        fn (array $query): bool => str_contains($query['query'], 'from `custom_reports`'),
    );
    DB::disableQueryLog();

    expect($reportLookups)->toHaveCount(1)
        ->and($summary->fresh()->cached_at)->toBeNull();
});

test('a rolled back write does not invalidate and the next write still does', function () {
    $report = CustomReport::factory()->createSimple([
        'name' => 'Order Report',
        'data_model' => Order::class,
    ]);

    $summary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
    ]);

    $order = Order::factory()->create();

    Order::observe(CacheInvalidationObserver::class);

    try {
        DB::transaction(function () use ($order): void {
            $order->update(['status' => 'doomed']);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect($summary->fresh()->cached_at)->not->toBeNull();

    $order->update(['status' => 'shipped']);

    expect($summary->fresh()->cached_at)->toBeNull();
});

test('queue workers and artisan commands register the invalidation observer', function () {
    $report = CustomReport::factory()->createSimple([
        'name' => 'Order Report',
        'data_model' => Order::class,
    ]);

    $summary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
    ]);

    $environment = app()['env'];
    app()['env'] = 'production';

    try {
        expect(app()->runningInConsole())->toBeTrue()
            ->and(app()->runningUnitTests())->toBeFalse();

        CacheInvalidationObserver::registerForDataLensModels();
    } finally {
        app()['env'] = $environment;
    }

    Order::factory()->create();

    expect($summary->fresh()->cached_at)->toBeNull();
});

test('a write with no tenant in context clears every tenant summary on a non-tagged store', function () {
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', storage_path('framework/testing/cache'));
    config()->set('data-lens.tenant_aware', true);
    Cache::flush();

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

    config()->set('data-lens.cache.tenant_resolver', fn (): null => null);
    Order::factory()->create(['tenant_id' => $tenantB]);

    expect($totalFor($tenantA))->toBe(2)
        ->and($totalFor($tenantB))->toBe(3);
});

test('a rolled back write on one model does not invalidate when a later transaction commits a different model', function (): void {
    $orderReport = CustomReport::factory()->createSimple([
        'name' => 'Order Report',
        'data_model' => Order::class,
    ]);
    $orderSummary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $orderReport->id,
    ]);

    $order = Order::factory()->create();
    $user = User::factory()->create();

    Order::observe(CacheInvalidationObserver::class);
    User::observe(CacheInvalidationObserver::class);

    try {
        DB::transaction(function () use ($order): void {
            $order->update(['status' => 'rolled_back']);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    DB::transaction(function () use ($user): void {
        $user->update(['name' => 'Committed User']);
    });

    expect($orderSummary->fresh()->cached_at)->not->toBeNull();
});

test('invalidation clears cached summaries even when host global scopes hide reports or summaries', function (): void {
    $report = CustomReport::factory()->createSimple([
        'name' => 'Scoped Order Report',
        'data_model' => Order::class,
    ]);
    $summary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
    ]);

    CustomReport::addGlobalScope('hide_all', fn (Builder $query) => $query->whereRaw('1 = 0'));
    CustomReportSummary::addGlobalScope('hide_all', fn (Builder $query) => $query->whereRaw('1 = 0'));

    try {
        app(ReportCacheInvalidation::class)->invalidateModelClass(Order::class);
    } finally {
        CustomReport::clearBootedModels();
        CustomReportSummary::clearBootedModels();
    }

    expect($summary->fresh()->cached_data)->toBeNull()
        ->and($summary->fresh()->cached_at)->toBeNull();
});

test('a write still invalidates when another connection opens and rolls back a transaction meanwhile', function (): void {
    config()->set('database.connections.dl_other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::purge('dl_other');

    $report = CustomReport::factory()->createSimple(['name' => 'Order Report', 'data_model' => Order::class]);
    $summary = CustomReportSummary::factory()->cached()->create(['custom_report_id' => $report->id]);
    $order = Order::factory()->create();

    Order::observe(CacheInvalidationObserver::class);

    $primary = DB::connection();
    $other = DB::connection('dl_other');

    $primary->beginTransaction();
    $other->beginTransaction();

    // Written on the primary connection while the other connection's transaction is the last one opened.
    $order->update(['status' => 'shipped']);

    $other->rollBack();
    $primary->commit();

    expect($summary->fresh()->cached_at)->toBeNull();
});
