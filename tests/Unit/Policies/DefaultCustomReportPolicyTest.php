<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Notification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Policies\DefaultCustomReportPolicy;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Database\Factories\TenantFactory;
use Padmission\DataLens\Tests\Database\Factories\UserFactory;

beforeEach(function (): void {
    Notification::fake();
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);
});

function makeTenantSharedReport(int $tenantId, int $creatorId): CustomReport
{
    $report = (new CustomReportFactory)->createSimple([
        'creator_id' => $creatorId,
    ]);
    $report->forceFill([
        'tenant_id' => $tenantId,
        'shared_with_tenant' => true,
    ])->save();

    return $report->fresh();
}

it('grants update/delete/share/schedule to the creator', function (): void {
    $policy = new DefaultCustomReportPolicy;
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $report = makeTenantSharedReport($tenant->id, $creator->id);

    expect($policy->update($creator, $report))->toBeTrue();
    expect($policy->delete($creator, $report))->toBeTrue();
    expect($policy->share($creator, $report))->toBeTrue();
    expect($policy->schedule($creator, $report))->toBeTrue();
});

it('denies update/delete/share to non-creator tenant members', function (): void {
    $policy = new DefaultCustomReportPolicy;
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $other = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $report = makeTenantSharedReport($tenant->id, $creator->id);

    expect($policy->update($other, $report))->toBeFalse();
    expect($policy->delete($other, $report))->toBeFalse();
    expect($policy->share($other, $report))->toBeFalse();
});

it('grants view to non-creator tenant members on shared reports', function (): void {
    $policy = new DefaultCustomReportPolicy;
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $other = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $report = makeTenantSharedReport($tenant->id, $creator->id);

    expect($policy->view($other, $report))->toBeTrue();
});

it('denies view to users in a different tenant', function (): void {
    $policy = new DefaultCustomReportPolicy;
    $tenant1 = (new TenantFactory)->create();
    $tenant2 = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant1->id]);
    $outsider = (new UserFactory)->create(['tenant_id' => $tenant2->id]);
    $report = makeTenantSharedReport($tenant1->id, $creator->id);

    expect($policy->view($outsider, $report))->toBeFalse();
});
