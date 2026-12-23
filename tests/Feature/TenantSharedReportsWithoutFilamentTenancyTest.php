<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Tests\Database\Factories\TenantFactory;
use Padmission\DataLens\Tests\Database\Factories\UserFactory;

// Hosts that scope tenants themselves without Filament tenancy never set a Filament tenant;
// TenantResolver finds their tenant through Laravel Context instead.
beforeEach(function (): void {
    Notification::fake();
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.user_sharing_enabled', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);
    config()->set('data-lens.features.sharing.auto_share_with_tenant', false);

    $this->tenant = (new TenantFactory)->create();
    $this->otherTenant = (new TenantFactory)->create();
    $this->sharer = (new UserFactory)->create(['tenant_id' => $this->tenant->id]);
    $this->teammate = (new UserFactory)->create(['tenant_id' => $this->tenant->id]);

    Context::add('tenant_id', $this->tenant->id);
});

afterEach(function (): void {
    Context::forget('tenant_id');
});

function teamReport(string $name, int $creatorId, int $tenantId, bool $sharedWithTenant): CustomReport
{
    $report = CustomReport::factory()->createSimple(['name' => $name, 'creator_id' => $creatorId]);
    $report->forceFill(['tenant_id' => $tenantId, 'shared_with_tenant' => $sharedWithTenant])->saveQuietly();

    return $report;
}

test('a teammate sees reports shared with their team under Shared with My Team', function () {
    $teamShared = teamReport('Team report', $this->sharer->id, $this->tenant->id, true);
    $notShared = teamReport('Private report', $this->sharer->id, $this->tenant->id, false);
    $otherTenantTeamShared = teamReport('Other tenant team report', $this->sharer->id, $this->otherTenant->id, true);

    $this->actingAs($this->teammate);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::SHARED_WITH_TEAM_TAB)
        ->assertCanSeeTableRecords([$teamShared])
        ->assertCanNotSeeTableRecords([$notShared, $otherTenantTeamShared]);
});

test('without a tenant from any source the team tab and team-shared reports stay hidden', function () {
    Context::forget('tenant_id');
    $teamShared = teamReport('Team report', $this->sharer->id, $this->tenant->id, true);

    $this->actingAs($this->teammate);

    Livewire::test(ListCustomReports::class)
        ->assertDontSeeText('Shared with My Team')
        ->assertCanNotSeeTableRecords([$teamShared]);
});

test('all reports keeps to the resolved tenant when nothing else scopes the reports', function () {
    $inTenant = teamReport('Private report', $this->sharer->id, $this->tenant->id, false);
    $inOtherTenant = teamReport('Other tenant private report', $this->sharer->id, $this->otherTenant->id, false);

    DataLens::showAllReportsTabWhen(fn (): bool => true);

    $this->actingAs($this->teammate);

    Livewire::test(ListCustomReports::class)
        ->set('activeTab', ListCustomReports::ALL_REPORTS_TAB)
        ->assertCanSeeTableRecords([$inTenant])
        ->assertCanNotSeeTableRecords([$inOtherTenant]);
})->after(fn () => DataLens::showAllReportsTabWhen(null));
