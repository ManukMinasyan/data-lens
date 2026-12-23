<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as TenantOwnedCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    Notification::fake();
    Config::set('data-lens.features.sharing.user_sharing_enabled', true);
    Config::set('data-lens.features.sharing.tenant_sharing_enabled', false);

    $this->sharer = User::factory()->create(['name' => 'Sharon Sharer']);
    $this->recipient = User::factory()->create(['name' => 'Rita Recipient']);
});

/**
 * Created quietly so the observer neither fills in a missing creator nor
 * announces tenant shares.
 */
function listingReport(string $name, ?int $creatorId, array $attributes = []): CustomReport
{
    return CustomReport::factory()->createQuietly([
        'name' => $name,
        'creator_id' => $creatorId,
        ...$attributes,
    ]);
}

test('without sharing the listing stays a single table of the user\'s own reports', function () {
    Config::set('data-lens.features.sharing.user_sharing_enabled', false);

    $own = listingReport('Own report', $this->recipient->id);
    $shared = listingReport('Shared report', $this->sharer->id);
    $shared->users()->attach($this->recipient->id);

    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', null)
        ->assertDontSeeText('Shared with Me')
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$shared]);
});

test('my custom reports and shared with me split exactly the reports the user can see', function () {
    $own = listingReport('Own report', $this->recipient->id);
    $ownAlsoShared = listingReport('Own report also shared', $this->recipient->id);
    $ownAlsoShared->users()->attach($this->recipient->id);
    $shared = listingReport('Shared report', $this->sharer->id);
    $shared->users()->attach($this->recipient->id);
    $sharedWithoutCreator = listingReport('Shared report without creator', null);
    $sharedWithoutCreator->users()->attach($this->recipient->id);
    $sharerOnly = listingReport('Sharer only report', $this->sharer->id);
    $sharedWithSomeoneElse = listingReport('Shared with someone else', $this->sharer->id);
    $sharedWithSomeoneElse->users()->attach(User::factory()->create()->id);

    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::MINE_TAB)
        ->assertSeeText(['My Custom Reports', 'Shared with Me'])
        ->assertCanSeeTableRecords([$own, $ownAlsoShared])
        ->assertCanNotSeeTableRecords([$shared, $sharedWithoutCreator, $sharerOnly, $sharedWithSomeoneElse])
        ->assertTableColumnHidden('shared_by')
        ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->assertCanSeeTableRecords([$shared, $sharedWithoutCreator])
        ->assertCanNotSeeTableRecords([$own, $ownAlsoShared, $sharerOnly, $sharedWithSomeoneElse])
        ->assertTableColumnVisible('shared_by')
        ->assertTableColumnStateSet('shared_by', 'Sharon Sharer', $shared);
});

test('the listing opens on the first tab that has reports', function () {
    $shared = listingReport('Shared report', $this->sharer->id);
    $shared->users()->attach($this->recipient->id);

    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->assertCanSeeTableRecords([$shared]);

    $own = listingReport('Own report', $this->recipient->id);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::MINE_TAB)
        ->assertCanSeeTableRecords([$own]);

    $this->actingAs(User::factory()->create());

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::MINE_TAB);
});

test('the listing does not open on my reports when the only one there is a draft', function () {
    $shared = listingReport('Shared report', $this->sharer->id);
    $shared->users()->attach($this->recipient->id);
    listingReport('Unsaved draft', $this->recipient->id, ['is_draft' => true]);

    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->assertCanSeeTableRecords([$shared]);
});

test('shared with me explains its empty state instead of offering to create a report', function () {
    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSeeText('Create a custom report to get started.')
        ->assertActionVisible(TestAction::make('create')->table())
        ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->assertSeeText(['No reports shared with you', 'Reports other users share with you will appear here.'])
        ->assertDontSeeText('Create a custom report to get started.')
        ->assertActionHidden(TestAction::make('create')->table())
        ->assertActionVisible('create');
});

test('tabs respect a host\'s configureTableUsing() changes', function () {
    DataLens::configureTableUsing(function (Table $table): Table {
        $table->getAction('create')?->hidden();

        return $table->modifyQueryUsing(fn (Builder $query): Builder => $query->where('name', 'not like', 'Archived%'));
    });

    $archivedOwn = listingReport('Archived own report', $this->recipient->id);
    $shared = listingReport('Shared report', $this->sharer->id);
    $shared->users()->attach($this->recipient->id);

    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->set('activeTab', ListCustomReports::MINE_TAB)
        ->assertCanNotSeeTableRecords([$archivedOwn])
        ->assertActionHidden(TestAction::make('create')->table());
})->after(fn () => DataLens::$configureTableUsing = null);

test('a recipient finds a shared report under shared with me, opens it and runs it', function () {
    $report = listingReport('Team roster', $this->sharer->id, [
        'data_model' => User::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
    $report->users()->attach($this->recipient->id);

    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->assertCanSeeTableRecords([$report])
        ->assertActionVisible(TestAction::make('view')->table($report));

    Livewire::test(ViewCustomReport::class, ['record' => $report->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeText('Team roster');

    Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => $report,
        'pageClass' => ViewCustomReport::class,
    ])
        ->assertSuccessful()
        ->assertSeeText(['Sharon Sharer', 'Rita Recipient']);
});

test('the all reports tab lists every report for the users the host approves, but never opens first', function () {
    $own = listingReport('Admin own report', $this->recipient->id);
    $othersPrivate = listingReport('Someone else private report', $this->sharer->id);
    $withoutCreator = listingReport('Report without creator', null);

    DataLens::showAllReportsTabWhen(fn (): bool => auth()->id() === $this->recipient->id);

    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::MINE_TAB)
        ->assertSeeText('All Reports')
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$othersPrivate, $withoutCreator])
        ->assertTableColumnHidden('created_by')
        ->set('activeTab', ListCustomReports::ALL_REPORTS_TAB)
        ->assertCanSeeTableRecords([$own, $othersPrivate, $withoutCreator])
        ->assertTableColumnVisible('created_by')
        ->assertTableColumnStateSet('created_by', 'Sharon Sharer', $othersPrivate)
        // Listing a report does not grant access to it: the policy still decides.
        ->assertActionHidden(TestAction::make('view')->table($othersPrivate))
        ->assertActionHidden(TestAction::make('delete')->table($othersPrivate))
        ->assertActionVisible(TestAction::make('delete')->table($own));

    $own->delete();

    Livewire::test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::MINE_TAB);
})->after(fn () => DataLens::showAllReportsTabWhen(null));

test('the all reports tab never lists another user\'s draft or working copy, whatever the report status filter', function (?bool $status) {
    $othersSaved = listingReport('Someone else saved report', $this->sharer->id);
    $othersDraft = listingReport('Someone else draft', $this->sharer->id, ['is_draft' => true]);
    $othersWorkingCopy = listingReport('Someone else working copy', $this->sharer->id, ['is_draft' => true, 'draft_of_id' => $othersSaved->id]);
    $ownDraft = listingReport('Own draft', $this->recipient->id, ['is_draft' => true]);

    DataLens::showAllReportsTabWhen(fn (): bool => auth()->id() === $this->recipient->id);

    $this->actingAs($this->recipient);

    $listing = Livewire::test(ListCustomReports::class)
        ->set('activeTab', ListCustomReports::ALL_REPORTS_TAB)
        ->filterTable('is_draft', $status)
        ->assertCanNotSeeTableRecords([$othersDraft, $othersWorkingCopy]);

    match ($status) {
        null => $listing->assertCanSeeTableRecords([$othersSaved, $ownDraft]),
        true => $listing->assertCanSeeTableRecords([$ownDraft]),
        false => $listing->assertCanSeeTableRecords([$othersSaved]),
    };
})->with([
    'all reports' => [null],
    'drafts only' => [true],
    'saved reports' => [false],
])->after(fn () => DataLens::showAllReportsTabWhen(null));

test('a user the host does not approve gets no all reports tab, even by asking for it', function () {
    $othersPrivate = listingReport('Someone else private report', $this->sharer->id);
    listingReport('Own report', $this->recipient->id);

    DataLens::showAllReportsTabWhen(fn (): bool => false);

    $this->actingAs($this->recipient);

    expect(array_keys(Livewire::test(ListCustomReports::class)->instance()->getTabs()))
        ->not->toContain(ListCustomReports::ALL_REPORTS_TAB);

    Livewire::withQueryParams(['tab' => ListCustomReports::ALL_REPORTS_TAB])
        ->test(ListCustomReports::class)
        ->assertSet('activeTab', ListCustomReports::MINE_TAB)
        ->assertCanNotSeeTableRecords([$othersPrivate])
        ->set('activeTab', ListCustomReports::ALL_REPORTS_TAB)
        ->assertSet('activeTab', ListCustomReports::MINE_TAB)
        ->assertCanNotSeeTableRecords([$othersPrivate]);
})->after(fn () => DataLens::showAllReportsTabWhen(null));

describe('with a host report model on a tenant panel', function () {
    beforeEach(function (): void {
        Config::set('data-lens.tenant_aware', true);
        Config::set('data-lens.column_names.tenant_foreign_key', 'tenant_id');
        Config::set('data-lens.features.sharing.tenant_sharing_enabled', true);

        $this->tenant = Tenant::create(['name' => 'Current tenant']);
        $this->otherTenant = Tenant::create(['name' => 'Other tenant']);

        $panel = Panel::make()
            ->id('shared-listing')
            ->path('shared-listing')
            ->tenant(Tenant::class)
            ->plugin(DataLensPlugin::make());
        app(PanelRegistry::class)->register($panel);

        // Panels register their routes at boot, so a panel added at runtime
        // needs Filament's route file loaded again for its URLs to resolve.
        require __DIR__ . '/../../vendor/filament/filament/routes/web.php';
        app('router')->getRoutes()->refreshNameLookups();

        DataLens::useCustomReportModel(TenantOwnedCustomReport::class);
        CustomReportResource::registerTenancyModelGlobalScope($panel);

        Filament::setCurrentPanel('shared-listing');
        Filament::setTenant($this->tenant);
    });

    afterEach(function (): void {
        DataLens::useCustomReportModel(CustomReport::class);
        Filament::setTenant(null);
        Filament::setCurrentPanel('admin');
    });

    test('tabs list the host model\'s reports in the current tenant only', function () {
        $inTenant = ['tenant_id' => $this->tenant->id];
        $inOtherTenant = ['tenant_id' => $this->otherTenant->id];

        $own = listingReport('Own report', $this->recipient->id, $inTenant);
        $shared = listingReport('Shared report', $this->sharer->id, $inTenant);
        $teamShared = listingReport('Team report', $this->sharer->id, [...$inTenant, 'shared_with_tenant' => true]);
        $teamAndDirectlyShared = listingReport('Team and direct report', $this->sharer->id, [...$inTenant, 'shared_with_tenant' => true]);
        $otherTenantShared = listingReport('Other tenant shared report', $this->sharer->id, $inOtherTenant);
        $otherTenantTeamShared = listingReport('Other tenant team report', $this->sharer->id, [...$inOtherTenant, 'shared_with_tenant' => true]);

        foreach ([$shared, $teamAndDirectlyShared, $otherTenantShared] as $report) {
            TenantOwnedCustomReport::withoutGlobalScopes()->find($report->id)->users()->attach($this->recipient->id);
        }

        $this->recipient->update(['tenant_id' => $this->tenant->id]);
        $this->actingAs($this->recipient);

        Livewire::test(ListCustomReports::class)
            ->assertSet('activeTab', ListCustomReports::MINE_TAB)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$shared, $teamShared, $teamAndDirectlyShared, $otherTenantShared, $otherTenantTeamShared])
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->assertCanSeeTableRecords([$shared, $teamAndDirectlyShared])
            ->assertCanNotSeeTableRecords([$own, $teamShared, $otherTenantShared, $otherTenantTeamShared])
            ->set('activeTab', ListCustomReports::SHARED_WITH_TEAM_TAB)
            ->assertCanSeeTableRecords([$teamShared])
            ->assertCanNotSeeTableRecords([$own, $shared, $teamAndDirectlyShared, $otherTenantShared, $otherTenantTeamShared])
            ->assertTableColumnStateSet('shared_by', 'Sharon Sharer', $teamShared)
            ->assertActionVisible(TestAction::make('view')->table($teamShared));

        Livewire::test(ViewCustomReport::class, ['record' => $teamShared->getRouteKey()])
            ->assertSuccessful()
            ->assertSeeText('Team report');

        Livewire::test(ViewCustomReport::class, ['record' => $otherTenantShared->getRouteKey()])
            ->assertNotFound();

        Config::set('data-lens.features.sharing.user_sharing_enabled', false);

        expect(array_keys(Livewire::test(ListCustomReports::class)->instance()->getTabs()))
            ->toBe([ListCustomReports::MINE_TAB, ListCustomReports::SHARED_WITH_TEAM_TAB]);
    });

    test('the all reports tab stays inside the current tenant', function () {
        $inTenant = listingReport('Private report in tenant', $this->sharer->id, ['tenant_id' => $this->tenant->id]);
        $inOtherTenant = listingReport('Private report in other tenant', $this->sharer->id, ['tenant_id' => $this->otherTenant->id]);

        DataLens::showAllReportsTabWhen(fn (): bool => true);

        $this->recipient->update(['tenant_id' => $this->tenant->id]);
        $this->actingAs($this->recipient);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::ALL_REPORTS_TAB)
            ->assertCanSeeTableRecords([$inTenant])
            ->assertCanNotSeeTableRecords([$inOtherTenant]);

        // Without a tenant the tab would have nothing to keep it inside one.
        Filament::setTenant(null);

        expect(array_keys(app(ListCustomReports::class)->getTabs()))
            ->not->toContain(ListCustomReports::ALL_REPORTS_TAB);
    })->after(fn () => DataLens::showAllReportsTabWhen(null));

    test('shared with me follows the host model\'s users relationship, as viewing the report does', function () {
        $report = listingReport('Shared in another tenant', $this->sharer->id, ['tenant_id' => $this->tenant->id]);
        $report->users()->attach($this->recipient->id, ['tenant_id' => $this->otherTenant->id]);

        $this->actingAs($this->recipient);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->assertCanNotSeeTableRecords([$report]);

        // An unknown or blank tab must not fall back to listing every report,
        // which would bring back the share the relationship excludes.
        Livewire::withQueryParams(['tab' => 'unknown'])
            ->test(ListCustomReports::class)
            ->assertSet('activeTab', ListCustomReports::MINE_TAB)
            ->assertCanNotSeeTableRecords([$report])
            ->set('activeTab', 'unknown')
            ->assertSet('activeTab', ListCustomReports::MINE_TAB)
            ->assertCanNotSeeTableRecords([$report])
            ->set('activeTab', null)
            ->assertSet('activeTab', ListCustomReports::MINE_TAB)
            ->assertCanNotSeeTableRecords([$report]);

        expect(Gate::allows('view', TenantOwnedCustomReport::find($report->id)))->toBeFalse();

        $report->users()->updateExistingPivot($this->recipient->id, ['tenant_id' => $this->tenant->id]);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->assertCanSeeTableRecords([$report]);

        expect(Gate::allows('view', TenantOwnedCustomReport::find($report->id)))->toBeTrue();
    });
});
