<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Padmission\DataLens\Contracts\UserDisplayFormatterContract;
use Padmission\DataLens\Contracts\UserFilterContract;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Events\CustomReportUserAttached;
use Padmission\DataLens\Listeners\SendReportSharedNotifications;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Notifications\ReportSharedNotification;
use Padmission\DataLens\Resources\CustomReportResource\Components\BasicInfoComponent;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    Config::set('data-lens.features.sharing.user_selection.filter_query', null);
    Config::set('data-lens.features.sharing.user_selection.display_formatter', null);
    Config::set('data-lens.features.sharing.notifications.database', true);
    Config::set('data-lens.features.sharing.notifications.email', true);
});

describe('User Selection Filtering', function () {
    test('applies filter class when configured', function () {
        $user1 = User::factory()->create(['name' => 'Test User']);
        $user2 = User::factory()->create(['name' => 'Other User']);

        // Create and bind a test filter class
        $filterClass = new class implements UserFilterContract
        {
            public function __invoke(Builder $query, ?CustomReport $report): Builder
            {
                return $query->where('name', 'like', '%Test%');
            }
        };
        app()->instance(TestUserFilter::class, $filterClass);
        Config::set('data-lens.features.sharing.user_selection.filter_query', TestUserFilter::class);

        $this->actingAs(User::factory()->create());

        $method = new ReflectionMethod(BasicInfoComponent::class, 'searchUsers');
        $results = $method->invoke(null, '');

        expect(array_keys($results))->toContain($user1->id)
            ->and(array_keys($results))->not->toContain($user2->id);
    });

    test('returns all users when no filter configured', function () {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $this->actingAs(User::factory()->create());

        $method = new ReflectionMethod(BasicInfoComponent::class, 'searchUsers');
        $results = $method->invoke(null, '');

        expect(array_keys($results))->toContain($user1->id)
            ->and(array_keys($results))->toContain($user2->id);
    });
});

describe('User Search', function () {
    test('matches percent and underscore in the search literally', function (string $search, string $expectedName) {
        $users = collect(['Ann_Lee', 'AnnXLee', '50% Club', '500 Club'])
            ->mapWithKeys(fn (string $name, int $index): array => [
                $name => User::factory()->create(['name' => $name, 'email' => "user{$index}@example.com"]),
            ]);

        $this->actingAs(User::factory()->create(['email' => 'searcher@example.com']));

        $results = (new ReflectionMethod(BasicInfoComponent::class, 'searchUsers'))->invoke(null, $search);

        expect(array_keys($results))->toBe([$users[$expectedName]->id]);
    })->with([
        'underscore' => ['n_L', 'Ann_Lee'],
        'percent sign' => ['0%', '50% Club'],
    ]);
});

describe('User Display Formatting', function () {
    test('applies formatter class when configured', function () {
        $user = User::factory()->create(['name' => 'John Doe', 'email' => 'john@example.com']);

        $formatterClass = new class implements UserDisplayFormatterContract
        {
            public function __invoke(Model $user): string
            {
                return "Custom: {$user->name}";
            }
        };
        app()->instance(TestUserFormatter::class, $formatterClass);
        Config::set('data-lens.features.sharing.user_selection.display_formatter', TestUserFormatter::class);

        $method = new ReflectionMethod(BasicInfoComponent::class, 'formatUserDisplay');
        $result = $method->invoke(null, $user);

        expect($result)->toBe('Custom: John Doe');
    });

    test('uses default format when no formatter configured', function () {
        $user = User::factory()->create(['name' => 'Jane Doe', 'email' => 'jane@example.com']);

        $method = new ReflectionMethod(BasicInfoComponent::class, 'formatUserDisplay');
        $result = $method->invoke(null, $user);

        expect($result)->toBe('Jane Doe (jane@example.com)');
    });
});

describe('Notifications', function () {
    test('dispatches event when user is added to report', function () {
        Event::fake([CustomReportUserAttached::class]);

        $creator = User::factory()->create();
        $sharedUser = User::factory()->create();

        $this->actingAs($creator);

        $report = CustomReport::factory()->create(['creator_id' => $creator->id]);
        $report->users()->attach($sharedUser->id);

        Event::assertDispatched(CustomReportUserAttached::class, function ($event) use ($report, $sharedUser, $creator) {
            return $event->report->id === $report->id
                && in_array($sharedUser->id, $event->userIds)
                && $event->attachedBy->id === $creator->id;
        });
    });

    test('sends notification when both channels enabled', function () {
        Notification::fake();

        $creator = User::factory()->create();
        $sharedUser = User::factory()->create();

        $report = CustomReport::factory()->create(['creator_id' => $creator->id]);

        $event = new CustomReportUserAttached($report, [$sharedUser->id], $creator);
        (new SendReportSharedNotifications)->handle($event);

        Notification::assertSentTo($sharedUser, ReportSharedNotification::class);
    });

    test('skips notification when both channels disabled', function () {
        Notification::fake();
        Config::set('data-lens.features.sharing.notifications.database', false);
        Config::set('data-lens.features.sharing.notifications.email', false);

        $creator = User::factory()->create();
        $sharedUser = User::factory()->create();

        $report = CustomReport::factory()->create(['creator_id' => $creator->id]);

        $event = new CustomReportUserAttached($report, [$sharedUser->id], $creator);
        (new SendReportSharedNotifications)->handle($event);

        Notification::assertNothingSent();
    });
});

describe('Saving shares from the edit form', function () {
    beforeEach(function () {
        Config::set('data-lens.features.sharing.user_sharing_enabled', true);
    });

    test('sends one notification per newly shared user', function () {
        $creator = User::factory()->create();
        $alreadyShared = User::factory()->create();
        $newlyShared = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach($alreadyShared->id);
        Notification::fake();
        $this->actingAs($creator);

        saveEditFormRelationships($report, ['users' => [$alreadyShared->id, $newlyShared->id]]);

        Notification::assertSentToTimes($newlyShared, ReportSharedNotification::class, 1);
        Notification::assertNotSentTo($alreadyShared, ReportSharedNotification::class);
    });

    test('keeps the editor on the share list when someone the report is shared with edits it', function () {
        Gate::before(fn (): bool => true);

        $creator = User::factory()->create();
        $editor = User::factory()->create();
        $otherRecipient = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach([$editor->id, $otherRecipient->id]);
        $this->actingAs($editor);

        saveEditFormRelationships($report);

        expect($report->users()->pluck('user_id')->all())
            ->toEqualCanonicalizing([$editor->id, $otherRecipient->id]);
    });

    test('a recipient who leaves while the owner has the form open stays removed when the owner saves', function () {
        $creator = User::factory()->create();
        $leaver = User::factory()->create();
        $stayer = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach([$leaver->id, $stayer->id]);
        $this->actingAs($creator);

        $component = Livewire::test(EditCustomReport::class, ['record' => $report->id]);

        $report->users()->detach($leaver->id);
        Notification::fake();

        $component->fillForm(['name' => 'Renamed while open']);
        $component->instance()->form->saveRelationships();

        expect($report->users()->pluck('user_id')->all())->toEqual([$stayer->id]);
        Notification::assertNotSentTo($leaver, ReportSharedNotification::class);
    });

    test('a recipient who leaves while the owner edits from the report page stays removed', function () {
        $creator = User::factory()->create();
        $leaver = User::factory()->create();
        $stayer = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach([$leaver->id, $stayer->id]);
        $this->actingAs($creator);

        $component = Livewire::test(ViewCustomReport::class, ['record' => $report->getKey()])
            ->mountAction('edit');

        $report->users()->detach($leaver->id);
        Notification::fake();

        $component->fillForm(['name' => 'Renamed from the report page']);
        $livewire = $component->instance();
        $livewire->getSchema($livewire->getMountedActionSchemaName())->saveRelationships();

        expect($report->users()->pluck('user_id')->all())->toEqual([$stayer->id]);
        Notification::assertNotSentTo($leaver, ReportSharedNotification::class);
    });

    test('a recipient the share picker hides is kept when the owner saves', function () {
        $creator = User::factory()->create();
        $hidden = User::factory()->create(['name' => 'Hidden recipient']);
        $visible = User::factory()->create();
        Config::set('data-lens.features.sharing.user_selection.filter_query', HideNamedRecipientFilter::class);
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach([$hidden->id, $visible->id]);
        $this->actingAs($creator);

        saveEditFormRelationships($report, ['name' => 'Renamed']);

        expect($report->users()->pluck('user_id')->all())
            ->toEqualCanonicalizing([$hidden->id, $visible->id]);
    });

    test('a second save from the open edit page compares against the first save', function () {
        $creator = User::factory()->create();
        $kept = User::factory()->create();
        $addedThenRemoved = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach($kept->id);
        $this->actingAs($creator);

        $page = Livewire::test(EditCustomReport::class, ['record' => $report->id])
            ->fillForm(['users' => [$kept->id, $addedThenRemoved->id]])
            ->instance();
        $page->form->saveRelationships();

        expect($report->users()->pluck('user_id')->all())
            ->toEqualCanonicalizing([$kept->id, $addedThenRemoved->id]);

        $page->data['users'] = [$kept->id];
        $page->form->saveRelationships();

        expect($report->users()->pluck('user_id')->all())->toEqual([$kept->id]);
    });

    test('a rolled-back save is retried in full on the next save', function () {
        $creator = User::factory()->create();
        $kept = User::factory()->create();
        $added = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach($kept->id);
        $this->actingAs($creator);

        $page = Livewire::test(EditCustomReport::class, ['record' => $report->id])
            ->fillForm(['users' => [$kept->id, $added->id]])
            ->instance();

        DB::beginTransaction();
        $page->form->saveRelationships();
        DB::rollBack();

        expect($report->users()->pluck('user_id')->all())->toEqual([$kept->id]);

        $page->form->saveRelationships();

        expect($report->users()->pluck('user_id')->all())->toEqualCanonicalizing([$kept->id, $added->id]);
    });

    test('the owner can still add and remove recipients from the form', function () {
        $creator = User::factory()->create();
        $removed = User::factory()->create();
        $kept = User::factory()->create();
        $added = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach([$removed->id, $kept->id]);
        $this->actingAs($creator);

        saveEditFormRelationships($report, ['users' => [$kept->id, $added->id]]);

        expect($report->users()->pluck('user_id')->all())
            ->toEqualCanonicalizing([$kept->id, $added->id]);
    });
});

describe('Backward Compatibility', function () {
    test('sharing works without any configuration', function () {
        Config::set('data-lens.features.sharing.notifications.database', false);
        Config::set('data-lens.features.sharing.notifications.email', false);

        $creator = User::factory()->create();
        $sharedUser = User::factory()->create();

        $this->actingAs($creator);

        $report = CustomReport::factory()->create(['creator_id' => $creator->id]);
        $report->users()->attach($sharedUser->id);

        expect($report->users()->where('user_id', $sharedUser->id)->exists())->toBeTrue();
    });

    test('works when user_selection config is null', function () {
        Config::set('data-lens.features.sharing.user_selection', null);

        $user = User::factory()->create();

        $availableUsers = User::query()->where('id', '!=', auth()->id())->get();

        expect($availableUsers->pluck('id')->toArray())->toContain($user->id);
    });
});

/**
 * Saves the edit form's relationships as the Save button does after validation. A full save is not
 * possible here because the data model Select only accepts models discovered in app/Models.
 *
 * @param  array<string, mixed>  $data
 */
function saveEditFormRelationships(CustomReport $report, array $data = []): void
{
    $component = Livewire::test(EditCustomReport::class, ['record' => $report->id]);

    if ($data !== []) {
        $component->fillForm($data);
    }

    $component->instance()->form->saveRelationships();
}

// Dummy classes for testing
class TestUserFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        return $query;
    }
}

class TestUserFormatter implements UserDisplayFormatterContract
{
    public function __invoke(Model $user): string
    {
        return $user->name;
    }
}

class HideNamedRecipientFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        return $query->where('name', '!=', 'Hidden recipient');
    }
}
