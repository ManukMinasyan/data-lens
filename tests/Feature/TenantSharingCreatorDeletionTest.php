<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Notification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Database\Factories\TenantFactory;
use Padmission\DataLens\Tests\Database\Factories\UserFactory;

beforeEach(function (): void {
    Notification::fake();
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);
});

it('keeps the report visible to tenant members after creator deletion', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = (new CustomReportFactory)->createSimple([
        'creator_id' => $creator->id,
    ]);
    $report->forceFill([
        'tenant_id' => $tenant->id,
        'shared_with_tenant' => true,
    ])->save();

    $creatorId = $creator->id;
    $creator->delete();

    CustomReport::query()
        ->where('creator_id', $creatorId)
        ->update(['creator_id' => null]);

    $report->refresh();

    expect($report->creator_id)->toBeNull();
    expect($report->isAccessibleBy($colleague))->toBeTrue();
});
