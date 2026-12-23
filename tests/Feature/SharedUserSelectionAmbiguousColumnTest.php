<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Components\BasicInfoComponent;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.column_names.tenant_foreign_key', 'tenant_id');

    // Host applications that isolate pivot rows per tenant add a tenant_id column
    // to the custom_report_user pivot. Mirror that so the BelongsToMany join
    // exposes tenant_id on both the users table and the pivot.
    if (! Schema::hasColumn('custom_report_user', 'tenant_id')) {
        Schema::table('custom_report_user', function ($table) {
            $table->unsignedBigInteger('tenant_id')->nullable();
        });
    }
});

test('scopeUsersQuery qualifies tenant_id so a tenant-aware pivot does not error', function () {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    Context::add('tenant_id', (string) $tenant->id);

    $creator = User::factory()->create(['tenant_id' => $tenant->id]);
    $this->actingAs($creator);

    $recipient = User::factory()->create(['tenant_id' => $tenant->id]);

    $report = CustomReport::factory()->create([
        'creator_id' => $creator->id,
        'tenant_id' => $tenant->id,
    ]);

    $report->users()->attach($recipient->id, ['tenant_id' => $tenant->id]);

    $scopeUsersQuery = (new ReflectionMethod(BasicInfoComponent::class, 'scopeUsersQuery'))
        ->getClosure();

    $relationship = $report->users();
    $scopeUsersQuery($relationship->getQuery(), $report);

    expect($relationship->getResults()->pluck('id')->all())->toContain($recipient->id);
});

test('scopeUsersQuery still isolates users by tenant after qualifying', function () {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    $otherTenant = Tenant::create(['name' => 'Tenant 2']);
    Context::add('tenant_id', (string) $tenant->id);

    $creator = User::factory()->create(['tenant_id' => $tenant->id]);
    $this->actingAs($creator);

    $sameTenantUser = User::factory()->create(['tenant_id' => $tenant->id]);
    $otherTenantUser = User::factory()->create(['tenant_id' => $otherTenant->id]);

    $scopeUsersQuery = (new ReflectionMethod(BasicInfoComponent::class, 'scopeUsersQuery'))
        ->getClosure();

    $query = User::query();
    $scopeUsersQuery($query, null);
    $visibleIds = $query->pluck('id')->all();

    expect($visibleIds)
        ->toContain($sameTenantUser->id)
        ->not->toContain($otherTenantUser->id);
});
