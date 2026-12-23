<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\AggregateFilterExpressionContent;
use Padmission\DataLens\Exceptions\MissingTenantException;
use Padmission\DataLens\Filters\Table\Strategies\AggregateFilterStrategy;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\TenantColumnInspector;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\CountryWithBrokenConnection;
use Padmission\DataLens\Tests\Fixtures\Models\CountryWithPhantomTenant;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\TenantAllowance;

/**
 * Some host apps register their tenant scopes in HTTP middleware, which never
 * runs inside a queue worker — so an export used to stream every tenant's rows
 * even though the on-screen table was scoped. With tenant awareness on, the
 * report's base query must constrain the base table itself, the same way the
 * aggregate subqueries already do.
 */
function tenantScopedReport(string $model): CustomReport
{
    return CustomReport::query()->create([
        'name' => 'Tenant Scope Test',
        'data_model' => $model,
        'columns' => [[
            'field' => 'name',
            'label' => 'Name',
            'type' => 'text',
            'classification' => 'simple',
        ]],
        'creator_id' => null,
    ]);
}

describe('report base query tenant scoping', function () {
    beforeEach(function () {
        $this->tenantA = Tenant::factory()->create(['name' => 'Tenant A']);
        $this->tenantB = Tenant::factory()->create(['name' => 'Tenant B']);

        User::factory()->create(['name' => 'User A1', 'tenant_id' => $this->tenantA->id]);
        User::factory()->create(['name' => 'User A2', 'tenant_id' => $this->tenantA->id]);
        User::factory()->create(['name' => 'User B1', 'tenant_id' => $this->tenantB->id]);
    });

    afterEach(function () {
        Context::forget('tenant_id');
        TenantAllowance::$allowed = false;
    });

    test('the base query only returns the acting tenant rows', function () {
        config()->set('data-lens.tenant_aware', true);
        Context::add('tenant_id', $this->tenantA->id);

        $report = tenantScopedReport(User::class);

        $names = app(ReportDataService::class)->buildQuery($report)->pluck('name');

        expect($names)->toContain('User A1', 'User A2')
            ->not->toContain('User B1');
    });

    test('the export data path is scoped the same way as the table', function () {
        config()->set('data-lens.tenant_aware', true);
        Context::add('tenant_id', $this->tenantA->id);

        $report = tenantScopedReport(User::class);

        $rows = app(ReportDataService::class)->getAllData($report);

        expect($rows)->toHaveCount(2);
    });

    test('no constraint is added when tenant awareness is off', function () {
        config()->set('data-lens.tenant_aware', false);
        Context::add('tenant_id', $this->tenantA->id);

        $report = tenantScopedReport(User::class);

        expect(app(ReportDataService::class)->buildQuery($report)->count())
            ->toBe(User::query()->count());
    });

    test('the query fails closed when no tenant is resolvable', function () {
        config()->set('data-lens.tenant_aware', true);

        $report = tenantScopedReport(User::class);

        expect(fn () => app(ReportDataService::class)->buildQuery($report)->count())
            ->toThrow(RuntimeException::class, 'Tenant awareness is enabled but no tenant is resolvable.');
    });

    test('a host allowance runs the query across tenants when no tenant is resolvable', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.tenant_context.allow_without_tenant', [TenantAllowance::class, 'allows']);
        TenantAllowance::$allowed = true;

        $report = tenantScopedReport(User::class);

        expect(app(ReportDataService::class)->buildQuery($report)->count())
            ->toBe(User::query()->count());
    });

    test('the host allowance is asked again for every query', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.tenant_context.allow_without_tenant', [TenantAllowance::class, 'allows']);
        $report = tenantScopedReport(User::class);

        TenantAllowance::$allowed = true;
        expect(app(ReportDataService::class)->buildQuery($report)->count())->toBe(User::query()->count());

        TenantAllowance::$allowed = false;
        expect(fn () => app(ReportDataService::class)->buildQuery($report)->count())
            ->toThrow(RuntimeException::class, 'Tenant awareness is enabled but no tenant is resolvable.');
    });

    test('a host allowance does not widen a query that has a tenant', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.tenant_context.allow_without_tenant', [TenantAllowance::class, 'allows']);
        TenantAllowance::$allowed = true;
        Context::add('tenant_id', $this->tenantA->id);

        $report = tenantScopedReport(User::class);

        expect(app(ReportDataService::class)->buildQuery($report)->pluck('name')->all())
            ->toEqualCanonicalizing(['User A1', 'User A2']);
    });

    test('a model without the tenant column needs no tenant', function () {
        config()->set('data-lens.tenant_aware', true);

        Country::query()->create(['name' => 'Armenia', 'code' => 'AM']);
        Country::query()->create(['name' => 'France', 'code' => 'FR']);

        $report = tenantScopedReport(Country::class);

        expect(app(ReportDataService::class)->buildQuery($report)->count())->toBe(2);
    });

    test('a model without the tenant column is left unconstrained', function () {
        config()->set('data-lens.tenant_aware', true);
        Context::add('tenant_id', $this->tenantA->id);

        Country::query()->create(['name' => 'Armenia', 'code' => 'AM']);
        Country::query()->create(['name' => 'France', 'code' => 'FR']);

        $report = tenantScopedReport(Country::class);

        expect(app(ReportDataService::class)->buildQuery($report)->count())->toBe(2);
    });

    test('a fillable tenant column the table does not have is ignored', function () {
        config()->set('data-lens.tenant_aware', true);
        Context::add('tenant_id', $this->tenantA->id);

        Country::query()->create(['name' => 'Armenia', 'code' => 'AM']);
        Country::query()->create(['name' => 'France', 'code' => 'FR']);

        $report = tenantScopedReport(CountryWithPhantomTenant::class);

        expect(app(ReportDataService::class)->buildQuery($report)->count())->toBe(2);
    });

    test('an inspection failure fails closed instead of reporting the column as absent', function () {
        $model = new CountryWithBrokenConnection;

        expect(fn () => TenantColumnInspector::modelHasTenantColumn($model))
            ->toThrow(RuntimeException::class, 'tenant column');

        // A second call must throw again: the failure was not cached as false.
        expect(fn () => TenantColumnInspector::modelHasTenantColumn($model))
            ->toThrow(RuntimeException::class, 'tenant column');
    });
});

function usersWithOrderCountAbove(int $count): Collection
{
    $filter = new AggregateFilterExpression('aggregate_expression', new AggregateFilterExpressionContent(
        relationship: 'orders',
        field: 'id',
        operator: 'greater_than',
        value: $count,
        aggregateFunction: 'COUNT',
        settings: [],
    ));

    return (new AggregateFilterStrategy)->apply(User::query(), $filter, User::class)->pluck('name');
}

describe('aggregate filter tenant scoping', function () {
    beforeEach(function () {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create(['name' => 'Tenant A']);
        $tenantB = Tenant::factory()->create(['name' => 'Tenant B']);
        $customer = User::factory()->create(['name' => 'Customer', 'tenant_id' => $tenantA->id]);

        Order::factory()->create(['user_id' => $customer->id, 'tenant_id' => $tenantA->id]);
        Order::factory()->count(2)->create(['user_id' => $customer->id, 'tenant_id' => $tenantB->id]);

        $this->tenantA = $tenantA;
    });

    afterEach(function () {
        Context::forget('tenant_id');
        TenantAllowance::$allowed = false;
    });

    test('only the acting tenant related rows are aggregated', function () {
        Context::add('tenant_id', $this->tenantA->id);

        expect(usersWithOrderCountAbove(0))->toContain('Customer')
            ->and(usersWithOrderCountAbove(1))->not->toContain('Customer');
    });

    test('the aggregate fails closed when no tenant is resolvable', function () {
        expect(fn () => usersWithOrderCountAbove(1))
            ->toThrow(RuntimeException::class, 'Tenant awareness is enabled but no tenant is resolvable.');
    });

    test('an aggregate on a tenant-owned relation fails closed when the report table has no tenant column', function () {
        $filter = new AggregateFilterExpression('aggregate_expression', new AggregateFilterExpressionContent(
            relationship: 'users',
            field: 'id',
            operator: 'greater_than',
            value: 0,
            aggregateFunction: 'COUNT',
            settings: [],
        ));

        expect(fn () => (new AggregateFilterStrategy)->apply(Country::query(), $filter, Country::class)->get())
            ->toThrow(MissingTenantException::class);
    });

    test('a host allowance aggregates across tenants when no tenant is resolvable', function () {
        config()->set('data-lens.tenant_context.allow_without_tenant', [TenantAllowance::class, 'allows']);
        TenantAllowance::$allowed = true;

        expect(usersWithOrderCountAbove(2))->toContain('Customer');
    });
});
