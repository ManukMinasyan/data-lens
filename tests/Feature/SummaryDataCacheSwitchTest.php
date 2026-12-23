<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Exceptions\MissingTenantException;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\TenantAllowance;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'data-lens.cache.enabled' => true,
        'data-lens.cache.force_in_local' => true,
    ]);

    $creator = User::factory()->create();
    $this->actingAs($creator);

    $this->summary = CustomReportSummary::factory()->create([
        'custom_report_id' => CustomReport::factory()->create(['creator_id' => $creator->id])->id,
        'configuration' => [
            'grouping' => ['columns' => []],
            'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
        ],
    ]);
});

function summaryTotal(CustomReportSummary $summary): int
{
    return (int) app(SummaryDataService::class)->getSummaryData($summary->fresh())->first()['total'];
}

it('serves cached summary figures while summary caching is on', function (): void {
    $usersBefore = User::query()->count();
    expect(summaryTotal($this->summary))->toBe($usersBefore);

    User::factory()->create();

    expect(summaryTotal($this->summary))->toBe($usersBefore);
});

it('recomputes summary figures on every read when summary caching is off', function (): void {
    config(['data-lens.cache.summary_data_enabled' => false]);

    $usersBefore = User::query()->count();
    expect(summaryTotal($this->summary))->toBe($usersBefore);

    User::factory()->create();

    expect(summaryTotal($this->summary))->toBe($usersBefore + 1)
        ->and($this->summary->fresh()->cached_at)->toBeNull();
});

it('refuses a cached cross-tenant summary to a request with no tenant and no allowance', function (): void {
    config([
        'data-lens.tenant_aware' => true,
        'data-lens.tenant_context.allow_without_tenant' => [TenantAllowance::class, 'allows'],
    ]);

    TenantAllowance::$allowed = true;
    expect(summaryTotal($this->summary))->toBe(User::query()->count());

    TenantAllowance::$allowed = false;
    expect(fn (): int => summaryTotal($this->summary))->toThrow(MissingTenantException::class);
})->after(function (): void {
    TenantAllowance::$allowed = false;
});

it('refuses a cached cross-tenant summary whose aggregate filter reaches a tenant-owned table', function (): void {
    $country = Country::query()->create(['name' => 'Armenia', 'code' => 'AM']);
    User::factory()->create(['country_id' => $country->id]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => CustomReport::factory()->create([
            'creator_id' => auth()->id(),
            'data_model' => Country::class,
            'filters' => [[
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'expressions' => [[
                        'type' => 'aggregate_expression',
                        'data' => [
                            'type' => 'aggregate',
                            'field' => 'id',
                            'value' => '0',
                            'fields' => [],
                            'operator' => 'greater_than',
                            'settings' => [],
                            'value_end' => null,
                            'value_start' => null,
                            'relationship' => 'users',
                            'aggregate_function' => 'count',
                            'child_relationship' => null,
                            'parent_relationship' => null,
                            'third_level_relationship' => null,
                        ],
                    ]],
                ],
            ]],
        ])->id,
        'configuration' => [
            'grouping' => ['columns' => []],
            'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
        ],
    ]);

    config([
        'data-lens.tenant_aware' => true,
        'data-lens.tenant_context.allow_without_tenant' => [TenantAllowance::class, 'allows'],
    ]);

    TenantAllowance::$allowed = true;
    expect(summaryTotal($summary))->toBe(1);

    TenantAllowance::$allowed = false;
    expect(fn (): int => summaryTotal($summary))->toThrow(MissingTenantException::class);
})->after(function (): void {
    TenantAllowance::$allowed = false;
});

it('keeps serving cached summary figures after the report stops building, when tenant awareness is off', function (): void {
    $usersBefore = User::query()->count();
    expect(summaryTotal($this->summary))->toBe($usersBefore);

    DB::table('custom_reports')->where('id', $this->summary->custom_report_id)->update(['data_model' => 'App\\Models\\Removed']);

    expect(summaryTotal($this->summary))->toBe($usersBefore);
});

it('keeps serving cached summary figures after the report stops building, to a reader with a tenant', function (): void {
    $tenant = Tenant::factory()->create();
    User::factory()->create(['tenant_id' => $tenant->id]);
    DB::table('custom_reports')->where('id', $this->summary->custom_report_id)->update(['tenant_id' => $tenant->id]);
    config(['data-lens.tenant_aware' => true]);
    Context::add('tenant_id', $tenant->id);

    $cached = summaryTotal($this->summary);
    expect($cached)->toBe(1);

    DB::table('custom_reports')->where('id', $this->summary->custom_report_id)->update(['data_model' => 'App\\Models\\Removed']);

    expect(summaryTotal($this->summary))->toBe($cached);
})->after(function (): void {
    Context::forget('tenant_id');
});

it('keeps serving cached summary figures after the report stops building, to a reader allowed across tenants', function (): void {
    config([
        'data-lens.tenant_aware' => true,
        'data-lens.tenant_context.allow_without_tenant' => [TenantAllowance::class, 'allows'],
    ]);
    TenantAllowance::$allowed = true;

    $cached = summaryTotal($this->summary);
    expect($cached)->toBe(User::query()->count());

    DB::table('custom_reports')->where('id', $this->summary->custom_report_id)->update(['data_model' => 'App\\Models\\Removed']);

    expect(summaryTotal($this->summary))->toBe($cached);
})->after(function (): void {
    TenantAllowance::$allowed = false;
});

it('keeps serving cached summary figures when a host scope hides the report, with tenant awareness off', function (): void {
    $usersBefore = User::query()->count();
    expect(summaryTotal($this->summary))->toBe($usersBefore);

    CustomReport::addGlobalScope('hidden', fn (Builder $query) => $query->whereRaw('1 = 0'));

    expect(summaryTotal($this->summary))->toBe($usersBefore);
})->after(function (): void {
    CustomReport::clearBootedModels();
});

it('does not poison cross-tenant summary cache when a tenantless reader cannot see the parent report', function (): void {
    config([
        'data-lens.tenant_aware' => true,
        'data-lens.tenant_context.allow_without_tenant' => [TenantAllowance::class, 'allows'],
    ]);

    $expectedCount = User::query()->count();
    TenantAllowance::$allowed = true;
    expect(summaryTotal($this->summary))->toBe($expectedCount);

    // A tenantless caller without allowance where the report is hidden by a host scope
    // gets an empty collection and must NOT overwrite the cross-tenant cache entry.
    TenantAllowance::$allowed = false;
    CustomReport::addGlobalScope('hidden', fn (Builder $query) => $query->whereRaw('1 = 0'));

    expect(app(SummaryDataService::class)->getSummaryData($this->summary->fresh()))->toBeEmpty();

    CustomReport::clearBootedModels();
    TenantAllowance::$allowed = true;

    expect(summaryTotal($this->summary))->toBe($expectedCount);
})->after(function (): void {
    CustomReport::clearBootedModels();
    TenantAllowance::$allowed = false;
});

it('refuses a summary on a global base model that aggregates a tenant-owned relationship when no tenant is set', function (): void {
    $country = Country::query()->create(['name' => 'Armenia', 'code' => 'AM']);
    User::factory()->create(['country_id' => $country->id]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => CustomReport::factory()->create([
            'creator_id' => auth()->id(),
            'data_model' => Country::class,
        ])->id,
        'configuration' => [
            'grouping' => ['columns' => []],
            'aggregations' => [['id' => 'total', 'source_column' => 'users.id', 'function' => 'count', 'label' => 'Total']],
        ],
    ]);

    config([
        'data-lens.tenant_aware' => true,
        'data-lens.tenant_context.allow_without_tenant' => [TenantAllowance::class, 'allows'],
    ]);

    TenantAllowance::$allowed = true;
    expect(summaryTotal($summary))->toBe(1);

    TenantAllowance::$allowed = false;
    expect(fn (): int => summaryTotal($summary))->toThrow(MissingTenantException::class);
})->after(function (): void {
    TenantAllowance::$allowed = false;
});

it('serves a viewer only their own cached figures once the report stops building', function (): void {
    $usersBefore = User::query()->count();
    expect(summaryTotal($this->summary))->toBe($usersBefore);

    DB::table('custom_reports')->where('id', $this->summary->custom_report_id)->update(['data_model' => 'App\\Models\\Removed']);

    // The viewer who cached the result keeps getting it until it expires...
    expect(summaryTotal($this->summary))->toBe($usersBefore);

    // ...but another viewer has no cached result of their own to fall back on.
    $this->actingAs(User::factory()->create());

    expect(fn (): int => summaryTotal($this->summary))->toThrow(Error::class);
});

it('stops serving a viewer their old figures once the summary cache is cleared', function (): void {
    expect(summaryTotal($this->summary))->toBe(User::query()->count());

    app(SummaryDataService::class)->clearSummaryCache($this->summary->fresh());
    DB::table('custom_reports')->where('id', $this->summary->custom_report_id)->update(['data_model' => 'App\\Models\\Removed']);

    expect(fn (): int => summaryTotal($this->summary))->toThrow(Error::class);
});
