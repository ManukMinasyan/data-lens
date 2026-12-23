<?php

declare(strict_types=1);

use Livewire\Livewire;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Tests\Database\Factories\TenantFactory;
use Padmission\DataLens\Tests\Database\Factories\UserFactory;

beforeEach(function (): void {
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);
    config()->set('data-lens.features.sharing.auto_share_with_tenant', false);
});

function sharedColumnCellHtml(?bool $sharedWithTenant): string
{
    $tenant = (new TenantFactory)->create();
    $user = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    test()->actingAs($user);

    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
    $report->forceFill([
        'tenant_id' => $tenant->id,
        'shared_with_tenant' => $sharedWithTenant,
    ])->saveQuietly();

    $html = Livewire::test(ListCustomReports::class)
        ->assertCanSeeTableRecords([$report])
        ->html();

    preg_match('/column\.shared_with_tenant".*?<\/td>/s', $html, $matches);

    return $matches[0] ?? '';
}

it('renders no badge for a report that is not shared with the team', function (?bool $flag): void {
    $cell = sharedColumnCellHtml($flag);

    expect($cell)->not->toBe('')
        ->and($cell)->not->toContain('fi-badge');
})->with([
    'false' => false,
    'null' => null,
]);

it('renders the Team-shared badge for a report shared with the team', function (): void {
    $cell = sharedColumnCellHtml(true);

    expect($cell)->toContain('fi-badge')
        ->and($cell)->toContain('Team-shared');
});
