<?php

declare(strict_types=1);

use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithTenants;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config(['data-lens.storage_disk' => 'local', 'data-lens.tenant_aware' => true]);
    // The download route is outside any Filament panel, so URL-based tenancy resolves no tenant.
    Context::forget('tenant_id');

    $this->tenant = Tenant::create(['name' => 'Current']);
    $this->otherTenant = Tenant::create(['name' => 'Other']);
});

afterEach(function (): void {
    Context::forget('tenant_id');
    UserWithTenants::$tenantIds = [];
});

function tenantExportUrl(User $user, Tenant $tenant): string
{
    $path = 'data-lens/exports/' . $user->getKey() . '/2026-12/tenant.csv';
    Storage::disk('local')->put($path, "a,b\n1,2\n");

    return URL::temporarySignedRoute('data-lens.export.download', now()->addHour(), [
        'path' => $path,
        'user' => (string) $user->getKey(),
        'user_type' => $user->getMorphClass(),
        'tenant' => (string) $tenant->getKey(),
    ]);
}

function filamentTenancyUser(): UserWithTenants
{
    app(PanelRegistry::class)->register(
        Panel::make()->id('export-tenancy')->path('export-tenancy')->tenant(Tenant::class)->plugin(DataLensPlugin::make())
    );

    return UserWithTenants::query()->findOrFail(User::factory()->create()->getKey());
}

it('lets a current Filament tenant member download outside the panel', function (): void {
    $user = filamentTenancyUser();
    UserWithTenants::$tenantIds = [$this->tenant->getKey()];

    $this->actingAs($user)->get(tenantExportUrl($user, $this->tenant))->assertOk();
});

it('refuses a user removed from the tenant, whether or not a tenant resolves', function (): void {
    $user = filamentTenancyUser();
    UserWithTenants::$tenantIds = [$this->otherTenant->getKey()];
    $url = tenantExportUrl($user, $this->tenant);

    $this->actingAs($user)->get($url)->assertForbidden();

    Context::add('tenant_id', (string) $this->tenant->getKey());
    $this->actingAs($user)->get($url)->assertForbidden();
});

it('compares the tenant column for users without Filament tenancy', function (): void {
    $user = User::factory()->create();
    $user->forceFill(['tenant_id' => $this->tenant->getKey()])->save();
    $url = tenantExportUrl($user, $this->tenant);

    $this->actingAs($user->fresh())->get($url)->assertOk();

    $user->forceFill(['tenant_id' => $this->otherTenant->getKey()])->save();
    $this->actingAs($user->fresh())->get($url)->assertForbidden();

    // The host resolved the link's tenant itself, so the column is only a home tenant.
    Context::add('tenant_id', (string) $this->tenant->getKey());
    $this->actingAs($user->fresh())->get($url)->assertOk();
});

it('needs a resolved matching tenant when membership is unknown', function (): void {
    $user = User::factory()->create();
    $url = tenantExportUrl($user, $this->tenant);

    $this->actingAs($user)->get($url)->assertForbidden();

    Context::add('tenant_id', (string) $this->otherTenant->getKey());
    $this->actingAs($user)->get($url)->assertForbidden();

    Context::add('tenant_id', (string) $this->tenant->getKey());
    $this->actingAs($user)->get($url)->assertOk();
});
