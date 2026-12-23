<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\Inputs\TextInputBuilder;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Components\BasicInfoComponent;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;
use Relaticle\CustomFields\Services\TenantContextService;

uses(TestCase::class);

describe('Multi-Tenancy & Cache Isolation Security', function () {
    beforeEach(function () {
        Cache::flush();
        Context::flush();
        TenantResolver::setOverrideTenantId(null);
    });

    afterEach(function () {
        config()->set('data-lens.tenant_aware', false);
        config()->set('data-lens.cache.tenant_resolver', null);
        Context::flush();
        TenantResolver::setOverrideTenantId(null);
    });

    test('TextInputBuilder datalist scopes suggestions to active tenant and fails closed without tenant', function () {
        config()->set('data-lens.tenant_aware', true);
        app()->setBasePath(dirname(__DIR__, 2));
        Filament::setCurrentPanel(Filament::getPanel('test'));
        DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        Order::factory()->create(['tenant_id' => $tenantA->id, 'status' => 'tenant-a-secret']);
        Order::factory()->create(['tenant_id' => $tenantB->id, 'status' => 'tenant-b-secret']);

        $builder = new TextInputBuilder;
        $component = $builder->build(Order::class);
        $datalistClosure = (new ReflectionProperty($component, 'datalistOptions'))->getValue($component);

        $get = Mockery::mock(Get::class);
        $get->shouldReceive('__invoke')->andReturnUsing(fn (string $key = '') => match ($key) {
            'field' => 'status',
            'operator' => 'equals',
            'text_value' => '',
            default => null,
        });

        // With no tenant, must fail closed and return []
        expect($datalistClosure($get))->toBe([]);

        // With Tenant A, must only return Tenant A's values
        Context::add('tenant_id', $tenantA->id);
        $values = $datalistClosure($get);

        expect($values)->toContain('tenant-a-secret')
            ->not->toContain('tenant-b-secret');
    });

    test('BasicInfoComponent saveUsersRelationship refuses cross-tenant user IDs', function () {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $ownerA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $colleagueA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $outsiderB = User::factory()->create(['tenant_id' => $tenantB->id]);

        $report = CustomReport::factory()->create([
            'creator_id' => $ownerA->id,
            'tenant_id' => $tenantA->id,
            'data_model' => Order::class,
        ]);

        $this->actingAs($ownerA);
        Context::add('tenant_id', $tenantA->id);

        $get = Mockery::mock(Get::class);
        $get->shouldReceive('__invoke')->with('users_on_open')->andReturn(null);
        $set = Mockery::mock(Set::class);

        $method = new ReflectionMethod(BasicInfoComponent::class, 'saveUsersRelationship');
        $method->invoke(null, Select::make('users'), $report, [$colleagueA->id, $outsiderB->id], $get, $set);

        $attachedIds = $report->fresh()->users()->pluck('users.id')->all();

        expect($attachedIds)->toContain($colleagueA->id)
            ->not->toContain($outsiderB->id);
    });

    test('BasicInfoComponent scopeUsersQuery fails closed when tenant is missing and supports tenant 0', function () {
        config()->set('data-lens.tenant_aware', true);

        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create(['tenant_id' => $tenant->id]);
        User::factory()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($owner);

        $method = new ReflectionMethod(BasicInfoComponent::class, 'scopeUsersQuery');

        // Missing tenant -> must return 0 users
        $noTenantUsers = $method->invoke(null, User::query())->get();
        expect($noTenantUsers)->toBeEmpty();

        // Tenant ID '0' must still apply tenant constraint rather than skipping
        Context::add('tenant_id', '0');
        $sql = $method->invoke(null, User::query())->toSql();
        expect($sql)->toContain('tenant_id');
    });

    test('CustomReport::isAccessibleBy enforces tenant boundary even for direct shares', function () {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $ownerA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $userB = User::factory()->create(['tenant_id' => $tenantB->id]);

        $reportA = CustomReport::factory()->create([
            'creator_id' => $ownerA->id,
            'tenant_id' => $tenantA->id,
            'data_model' => Order::class,
        ]);

        // Even if a pivot row exists across tenants, isAccessibleBy must deny
        $reportA->users()->attach($userB->id);
        $reportA->load('users');

        expect($reportA->isAccessibleBy($ownerA))->toBeTrue()
            ->and($reportA->isAccessibleBy($userB))->toBeFalse();
    });

    test('ExportContext tenant override beats a host custom tenant_resolver', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', fn (): string => '999');

        $tenantA = Tenant::factory()->create();
        $ownerA = User::factory()->create(['tenant_id' => $tenantA->id]);

        $report = CustomReport::factory()->create([
            'creator_id' => $ownerA->id,
            'tenant_id' => $tenantA->id,
            'data_model' => Order::class,
        ]);

        $resolvedInsideExport = null;

        app(ExportContext::class)->run($report, $ownerA->id, function () use (&$resolvedInsideExport): void {
            $resolvedInsideExport = TenantResolver::getTenantId();
        });

        expect($resolvedInsideExport)->toBe((string) $tenantA->id)
            ->and(TenantResolver::getTenantId())->toBe('999');
    });

    test('DataLensApiAuth does not pollute tenant Context before authentication succeeds', function () {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => (string) Str::uuid(),
            'creator_id' => User::factory()->create(['tenant_id' => $tenantA->id])->id,
            'tenant_id' => $tenantA->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', 'good-key')),
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);

        $this->withHeader('X-API-Key', 'wrong-key')
            ->getJson("/api/data-lens/reports/{$report->api_uuid}/data")
            ->assertStatus(401);

        expect(Context::get('tenant_id'))->toBeNull();
    });

    test('CacheManager clearing one tenant type tag does not flush another tenant', function () {
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
        config()->set('data-lens.tenant_aware', true);

        // Use array driver (which supports tags)
        config()->set('cache.default', 'array');

        Context::add('tenant_id', '1');
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'fields', ['a']);

        Context::add('tenant_id', '2');
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'fields', ['b']);

        // Clear only Tenant 1
        Context::add('tenant_id', '1');
        CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);

        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'fields'))->toBeNull();

        // Tenant 2 must remain intact
        Context::add('tenant_id', '2');
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'fields'))->toBe(['b']);
    });

    test('CacheManager isolates tenant 0 from tenantless cache entries', function () {
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
        config()->set('data-lens.tenant_aware', true);
        config()->set('cache.default', 'array');

        Context::flush();
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'k', 'global_val');

        Context::add('tenant_id', '0');
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'k'))->toBeNull();

        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'k', 'tenant_zero_val');

        Context::flush();
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'k'))->toBe('global_val');
    });

    test('putWithReportTags works on tagged cache stores and global clear invalidates all tenants', function (): void {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
        config()->set('cache.default', 'array');

        Context::add('tenant_id', '1');
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'schema_key', 'tenant_1_schema');
        CacheManager::putWithReportTags(CacheManager::TYPE_REPORT_DATA, 'rep_1', ['rows' => [1]], 1, 10);

        Context::add('tenant_id', '2');
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'schema_key', 'tenant_2_schema');

        // Clearing as tenant 1 must NOT clear tenant 2
        Context::add('tenant_id', '1');
        CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'schema_key'))->toBeNull();

        Context::add('tenant_id', '2');
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'schema_key'))->toBe('tenant_2_schema');

        // Global/CLI clear (no active tenant) MUST clear every tenant's entries
        Context::flush();
        CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);

        Context::add('tenant_id', '2');
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'schema_key'))->toBeNull();
    });

    test('tampering users_on_open to null does not detach hidden recipients and honors returning UserFilterContract', function (): void {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.features.sharing.user_sharing_enabled', true);

        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Owner']);
        $visible = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Visible']);
        $hidden = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hidden']);

        $filter = new class
        {
            public function __invoke(Builder $query): Builder
            {
                // Intentionally return a fresh query (simulating host filters that rebuild or join)
                return User::query()->where('name', '!=', 'Hidden');
            }
        };

        config()->set('data-lens.features.sharing.user_selection.filter_query', $filter::class);
        app()->instance($filter::class, $filter);
        Context::add('tenant_id', $tenant->id);
        $this->actingAs($owner);

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $owner->id,
            'tenant_id' => $tenant->id,
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
        ]);
        $report->users()->attach([$hidden->id]);

        $component = Livewire::test(EditCustomReport::class, [
            'record' => $report->getKey(),
        ])
            ->set('data.users_on_open', null)
            ->set('data.users', [$visible->id]);

        $component->instance()->form->saveRelationships();

        $attachedIds = $report->users()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        expect($attachedIds)->toContain($hidden->id)
            ->and($attachedIds)->toContain($visible->id);
    });

    test('API rejects a report with null tenant_id when tenant_aware is enabled', function (): void {
        config()->set('data-lens.tenant_aware', true);

        Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
            Route::get('{uuid}/data', [ReportController::class, 'data'])
                ->middleware([DataLensApiAuth::class]);
        });

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        User::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Tenant A Secret']);
        User::factory()->create(['tenant_id' => $tenantB->id, 'name' => 'Tenant B Secret']);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'tenant_id' => null,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');
        $response->assertForbidden();
        expect($response->getContent())->not->toContain('Tenant A Secret')
            ->and($response->getContent())->not->toContain('Tenant B Secret');
    });

    test('API rejects a report with null tenant_id even when a host resolver resolves a tenant', function (): void {
        config()->set('data-lens.tenant_aware', true);

        Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
            Route::get('{uuid}/data', [ReportController::class, 'data'])
                ->middleware([DataLensApiAuth::class]);
        });

        $tenantA = Tenant::factory()->create();
        User::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Tenant A Secret']);
        config()->set('data-lens.cache.tenant_resolver', fn (): string => (string) $tenantA->id);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'tenant_id' => null,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
        ]);

        $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data')->assertForbidden();
    });

    test('API scopes rows to the report tenant, not to a host resolver tenant', function (): void {
        config()->set('data-lens.tenant_aware', true);

        Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
            Route::get('{uuid}/data', [ReportController::class, 'data'])
                ->middleware([DataLensApiAuth::class]);
        });

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        User::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Tenant A Secret']);
        User::factory()->create(['tenant_id' => $tenantB->id, 'name' => 'Tenant B Row']);
        config()->set('data-lens.cache.tenant_resolver', fn (): string => (string) $tenantA->id);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
        ]);
        $report->forceFill(['tenant_id' => $tenantB->id])->save();

        $body = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data')->assertOk()->getContent();

        expect($body)->toContain('Tenant B Row')
            ->not->toContain('Tenant A Secret')
            ->and(TenantResolver::getOverrideTenantId())->toBeNull();
    });

    test('ExportContext binds the custom-fields tenant to the report tenant and restores it', function (): void {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $ownerA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $report = CustomReport::factory()->create([
            'creator_id' => $ownerA->id,
            'tenant_id' => $tenantA->id,
            'data_model' => Order::class,
        ]);

        TenantContextService::setTenantId('999');
        $insideExport = null;

        try {
            app(ExportContext::class)->run($report, $ownerA->id, function () use (&$insideExport): void {
                $insideExport = TenantContextService::getCurrentTenantId();
            });

            expect((string) $insideExport)->toBe((string) $tenantA->id)
                ->and((string) TenantContextService::getCurrentTenantId())->toBe('999');
        } finally {
            TenantContextService::setTenantId(null);
        }
    });

    test('clearing a type as a tenant also clears that tenant custom-TTL report entries', function (): void {
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
        config()->set('data-lens.tenant_aware', true);
        config()->set('cache.default', 'array');

        Context::add('tenant_id', '1');
        CacheManager::putWithReportTagsAndCustomTtl(CacheManager::TYPE_SUMMARY_DATA, 'summary_5_data', ['one'], 7, 600, 5);

        Context::add('tenant_id', '2');
        CacheManager::putWithReportTagsAndCustomTtl(CacheManager::TYPE_SUMMARY_DATA, 'summary_5_data', ['two'], 7, 600, 5);

        Context::add('tenant_id', '1');
        CacheManager::clear(CacheManager::TYPE_SUMMARY_DATA);

        expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, 'summary_5_data', 7, 5))->toBeNull();

        Context::add('tenant_id', '2');
        expect(CacheManager::getWithReportTags(CacheManager::TYPE_SUMMARY_DATA, 'summary_5_data', 7, 5))->toBe(['two']);
    });

    test('ofMany constraint copying keeps expression columns instead of throwing', function (): void {
        $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));
        $method = new ReflectionMethod(TableColumnConfigurator::class, 'shouldSkipOfManyConstraint');

        $where = ['type' => 'In', 'column' => DB::raw('LOWER(status)'), 'values' => ['active'], 'boolean' => 'and'];

        expect($method->invoke($configurator, $where))->toBeFalse();
    });

    test('ofMany sort subquery applies a whereNull tenant constraint', function (): void {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $tenantless = Order::factory()->create(['user_id' => $user->id, 'tenant_id' => null]);
        Order::factory()->create(['user_id' => $user->id, 'tenant_id' => $tenant->id]);

        $relation = $user->hasOne(Order::class)->ofMany(['id' => 'max'], function (Builder $query): void {
            $query->whereNull('orders.tenant_id');
        });

        $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));
        $method = new ReflectionMethod(TableColumnConfigurator::class, 'buildOfManyAggregateSubQuery');
        $aggregate = $method->invoke($configurator, new Order, 'orders', 'user_id', $relation->getOneOfManySubQuery());

        expect((int) $aggregate->where('user_id', $user->id)->value('id_aggregate'))->toBe($tenantless->id);
    });

    test('ExportContext restores an absent custom-fields binding instead of pinning the Filament tenant', function (): void {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $tenantC = Tenant::factory()->create();
        $ownerA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $report = CustomReport::factory()->create([
            'creator_id' => $ownerA->id,
            'tenant_id' => $tenantA->id,
            'data_model' => Order::class,
        ]);

        filament()->setTenant($tenantA, isQuiet: true);

        try {
            app(ExportContext::class)->run($report, $ownerA->id, fn (): null => null);

            filament()->setTenant($tenantC, isQuiet: true);

            expect((string) TenantContextService::getCurrentTenantId())->toBe((string) $tenantC->id);
        } finally {
            filament()->setTenant(null, isQuiet: true);
            TenantContextService::setTenantId(null);
        }
    });

    test('the API restores an absent custom-fields binding instead of pinning the Filament tenant', function (): void {
        config()->set('data-lens.tenant_aware', true);

        Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
            Route::get('{uuid}/data', [ReportController::class, 'data'])
                ->middleware([DataLensApiAuth::class]);
        });

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $tenantC = Tenant::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
        ]);
        $report->forceFill(['tenant_id' => $tenantB->id])->save();

        filament()->setTenant($tenantA, isQuiet: true);

        try {
            $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data')->assertOk();

            filament()->setTenant($tenantC, isQuiet: true);

            expect((string) TenantContextService::getCurrentTenantId())->toBe((string) $tenantC->id);
        } finally {
            filament()->setTenant(null, isQuiet: true);
            TenantContextService::setTenantId(null);
        }
    });

    test('ExportContext binds custom-field lookups to the report tenant over a host custom-fields resolver', function (): void {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $ownerB = User::factory()->create(['tenant_id' => $tenantB->id]);
        $report = CustomReport::factory()->create([
            'creator_id' => $ownerB->id,
            'tenant_id' => $tenantB->id,
            'data_model' => Order::class,
        ]);

        TenantContextService::setTenantResolver(fn (): int => $tenantA->id);
        $insideExport = null;

        try {
            app(ExportContext::class)->run($report, $ownerB->id, function () use (&$insideExport): void {
                $insideExport = TenantContextService::getCurrentTenantId();
            });

            expect((string) $insideExport)->toBe((string) $tenantB->id)
                ->and((string) TenantContextService::getCurrentTenantId())->toBe((string) $tenantA->id);
        } finally {
            TenantContextService::clearTenantResolver();
        }
    });

    test('the API binds custom-field lookups to the report tenant over a host custom-fields resolver', function (): void {
        config()->set('data-lens.tenant_aware', true);

        Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
            Route::get('{uuid}/cf-tenant', fn () => response()->json(['tenant' => (string) TenantContextService::getCurrentTenantId()]))
                ->middleware([DataLensApiAuth::class]);
        });

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
        ]);
        $report->forceFill(['tenant_id' => $tenantB->id])->save();

        TenantContextService::setTenantResolver(fn (): int => $tenantA->id);

        try {
            $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/cf-tenant')
                ->assertOk()
                ->assertJson(['tenant' => (string) $tenantB->id]);

            expect((string) TenantContextService::getCurrentTenantId())->toBe((string) $tenantA->id);
        } finally {
            TenantContextService::clearTenantResolver();
        }
    });

    test('ofMany sort subquery keeps an orWhereNull tenant constraint as OR and matches the relation result', function (): void {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $otherUser = User::factory()->create(['tenant_id' => $tenant->id]);
        Order::factory()->create(['user_id' => $user->id, 'tenant_id' => $tenant->id, 'status' => 'paid']);
        Order::factory()->create(['user_id' => $user->id, 'tenant_id' => null, 'status' => 'paid']);
        Order::factory()->create(['user_id' => $user->id, 'tenant_id' => $otherTenant->id, 'status' => 'paid']);
        Order::factory()->create(['user_id' => $otherUser->id, 'tenant_id' => null, 'status' => 'pending']);

        $relation = $user->hasOne(Order::class)->ofMany(['id' => 'max'], function (Builder $query) use ($tenant): void {
            $query->where('orders.status', 'paid')
                ->where('orders.tenant_id', $tenant->id)
                ->orWhereNull('orders.tenant_id');
        }, 'scopedLatestOrder');
        $shown = $relation->getResults();

        $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));
        $method = new ReflectionMethod(TableColumnConfigurator::class, 'buildOfManyAggregateSubQuery');
        $aggregate = $method->invoke($configurator, new Order, 'orders', 'user_id', $relation->getOneOfManySubQuery());

        expect($shown)->not->toBeNull()
            ->and((int) $aggregate->where('user_id', $user->id)->value('id_aggregate'))->toBe($shown->id);
    });

    test('a tenant whose id is the string global does not reuse tenantless filter types', function (): void {
        config()->set('data-lens.tenant_aware', true);
        $model = 'Padmission\\DataLens\\Tests\\Fixtures\\Models\\MissingFilterTypeModel';

        Context::add('tenant_id', 'global');
        // Filter type cache keys are connection-aware: {connection}.{model}.{field}.
        $connection = (string) config('database.default');
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, "{$connection}.{$model}.notes", FilterType::DATE);

        Context::forget('tenant_id');
        $tenantless = FilterTypeResolver::resolve('notes', $model);

        Context::add('tenant_id', 'global');

        expect($tenantless)->not->toBe(FilterType::DATE)
            ->and(FilterTypeResolver::resolve('notes', $model))->toBe(FilterType::DATE);
    });

    test('ofMany sort subquery keeps a non-tenant whereNull next to an orWhere tenant constraint', function (): void {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $unshipped = Order::factory()->create(['user_id' => $user->id, 'tenant_id' => $otherTenant->id, 'status' => 'paid', 'shipped_at' => null]);
        Order::factory()->create(['user_id' => $user->id, 'tenant_id' => $otherTenant->id, 'status' => 'paid', 'shipped_at' => now()]);

        $relation = $user->hasOne(Order::class)->ofMany(['id' => 'max'], function (Builder $query) use ($tenant): void {
            $query->where('orders.status', 'paid')
                ->whereNull('orders.shipped_at')
                ->orWhere('orders.tenant_id', $tenant->id);
        }, 'unshippedPaidOrder');
        $shown = $relation->getResults();

        $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));
        $method = new ReflectionMethod(TableColumnConfigurator::class, 'buildOfManyAggregateSubQuery');
        $aggregate = $method->invoke($configurator, new Order, 'orders', 'user_id', $relation->getOneOfManySubQuery());

        expect($shown?->id)->toBe($unshipped->id)
            ->and((int) $aggregate->where('user_id', $user->id)->value('id_aggregate'))->toBe($unshipped->id);
    });
});
