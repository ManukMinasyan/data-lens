<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Padmission\DataLens\Events\CustomReportRemovedFromList;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Database\Factories\TenantFactory;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    Notification::fake();
    Config::set('data-lens.features.sharing.user_sharing_enabled', true);
    Config::set('data-lens.features.sharing.tenant_sharing_enabled', false);

    $this->creator = User::factory()->create();
    $this->recipient = User::factory()->create();
    $this->otherRecipient = User::factory()->create();

    $this->report = CustomReport::factory()->createQuietly([
        'name' => 'Shared report',
        'creator_id' => $this->creator->id,
    ]);
    $this->report->users()->attach([$this->recipient->id, $this->otherRecipient->id]);
});

/**
 * Calls the action the way a forged Livewire request would, skipping the hidden button.
 *
 * @return array<int, array<string, mixed>>
 */
function forgedRemoveFromList(): array
{
    return [[
        'name' => 'removeFromList',
        'arguments' => [],
        'context' => [],
        'data' => [],
    ]];
}

test('a recipient removes a shared report from their own list only', function () {
    $this->actingAs($this->recipient);

    Livewire::test(ListCustomReports::class)
        ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->assertActionVisible(TestAction::make('removeFromList')->table($this->report))
        ->callAction(TestAction::make('removeFromList')->table($this->report))
        ->assertHasNoActionErrors()
        ->assertCanNotSeeTableRecords([$this->report]);

    expect(CustomReport::find($this->report->id))->not->toBeNull()
        ->and($this->report->users()->pluck('user_id')->all())->toBe([$this->otherRecipient->id]);
});

test('a recipient removes a shared report from the report page and returns to the list', function () {
    $this->actingAs($this->recipient);

    Livewire::test(ViewCustomReport::class, ['record' => $this->report->getRouteKey()])
        ->assertActionVisible('removeFromList')
        ->callAction('removeFromList')
        ->assertRedirect(CustomReportResource::getUrl('index'));

    expect($this->report->users()->pluck('user_id')->all())->toBe([$this->otherRecipient->id]);
});

test('removing a report from your list announces it once, for the audit trail', function () {
    Event::fake([CustomReportRemovedFromList::class]);
    $this->actingAs($this->recipient);

    Livewire::test(ViewCustomReport::class, ['record' => $this->report->getRouteKey()])
        ->callAction('removeFromList');

    // A second request that passed authorization before the first one detached finds nothing to remove.
    CustomReportResource::removeFromListAction()->record($this->report)->call();

    Event::assertDispatchedTimes(CustomReportRemovedFromList::class, 1);
    Event::assertDispatched(
        CustomReportRemovedFromList::class,
        fn (CustomReportRemovedFromList $event): bool => $event->report->is($this->report) && $event->user->is($this->recipient),
    );
});

test('the creator does not get remove from my list', function () {
    $this->report->users()->attach($this->creator->id);
    $this->actingAs($this->creator);

    Livewire::test(ListCustomReports::class)
        ->assertActionHidden(TestAction::make('removeFromList')->table($this->report));

    Livewire::test(ViewCustomReport::class, ['record' => $this->report->getRouteKey()])
        ->assertActionHidden('removeFromList')
        ->set('mountedActions', forgedRemoveFromList())
        ->call('callMountedAction');

    expect($this->report->users()->count())->toBe(3);
});

test('a user the report is not shared with cannot remove it, even by a crafted call', function () {
    $outsider = User::factory()->create();
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'view' ? true : null);
    $this->actingAs($outsider);

    expect(Utils::canRemoveFromList($this->report))->toBeFalse();

    Livewire::test(ViewCustomReport::class, ['record' => $this->report->getRouteKey()])
        ->assertActionHidden('removeFromList')
        ->set('mountedActions', forgedRemoveFromList())
        ->call('callMountedAction')
        ->assertNoRedirect();

    expect($this->report->users()->pluck('user_id')->all())
        ->toEqualCanonicalizing([$this->recipient->id, $this->otherRecipient->id]);
});

test('a host policy can refuse leaving a report', function () {
    Gate::define('leave', fn (): bool => false);
    $this->actingAs($this->recipient);

    Livewire::test(ViewCustomReport::class, ['record' => $this->report->getRouteKey()])
        ->assertActionHidden('removeFromList')
        ->set('mountedActions', forgedRemoveFromList())
        ->call('callMountedAction');

    expect($this->report->users()->count())->toBe(2);
});

test('without user sharing there is nothing to remove', function () {
    Config::set('data-lens.features.sharing.user_sharing_enabled', false);
    $this->actingAs($this->recipient);

    expect(Utils::canRemoveFromList($this->report))->toBeFalse();
});

describe('with tenant sharing', function () {
    beforeEach(function (): void {
        Config::set('data-lens.tenant_aware', true);
        Config::set('data-lens.features.sharing.tenant_sharing_enabled', true);
        Config::set('data-lens.features.sharing.auto_share_with_tenant', false);

        $this->tenant = (new TenantFactory)->create();
        $this->otherTenant = (new TenantFactory)->create();

        foreach ([$this->creator, $this->recipient, $this->otherRecipient] as $user) {
            $user->update(['tenant_id' => $this->tenant->id]);
        }

        $this->report->forceFill(['tenant_id' => $this->tenant->id])->saveQuietly();

        Context::add('tenant_id', $this->tenant->id);
    });

    afterEach(function (): void {
        Context::forget('tenant_id');
    });

    test('a recipient in the report\'s tenant can remove it', function () {
        $this->actingAs($this->recipient);

        Livewire::test(ViewCustomReport::class, ['record' => $this->report->getRouteKey()])
            ->assertActionVisible('removeFromList')
            ->set('mountedActions', forgedRemoveFromList())
            ->call('callMountedAction');

        expect($this->report->users()->pluck('user_id')->all())->toBe([$this->otherRecipient->id]);
    });

    test('a tenant-shared report cannot be removed from one person\'s list', function () {
        $this->report->forceFill(['shared_with_tenant' => true])->saveQuietly();
        $this->actingAs($this->recipient);

        Livewire::test(ViewCustomReport::class, ['record' => $this->report->getRouteKey()])
            ->assertActionHidden('removeFromList')
            ->set('mountedActions', forgedRemoveFromList())
            ->call('callMountedAction');

        expect($this->report->users()->count())->toBe(2);
    });

    test('a report outside the current tenant cannot be removed', function () {
        $this->actingAs($this->recipient);

        Context::add('tenant_id', $this->otherTenant->id);
        expect(Utils::canRemoveFromList($this->report))->toBeFalse();

        Context::forget('tenant_id');
        expect(Utils::canRemoveFromList($this->report))->toBeFalse();
    });
});
