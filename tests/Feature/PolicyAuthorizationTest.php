<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Policies\DefaultCustomReportPolicy;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ManageCustomReportSchedules;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SchedulesRelationManager;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

describe('Utils::checkPolicyOrAllow', function () {
    test('returns true when model is null', function () {
        expect(Utils::checkPolicyOrAllow('manageSchedules', null))->toBeTrue();
    });

    test('returns true when no policy exists and no gate defined', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        expect(Utils::checkPolicyOrAllow('someRandomAbility', $report))->toBeTrue();
    });

    test('respects gate definition returning false', function () {
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('manageSchedules', fn ($authUser, $model) => false);

        expect(Utils::checkPolicyOrAllow('manageSchedules', $report))->toBeFalse();
    });

    test('respects gate definition returning true', function () {
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('manageSchedules', fn ($authUser, $model) => true);

        expect(Utils::checkPolicyOrAllow('manageSchedules', $report))->toBeTrue();
    });

    test('allows access when gate not defined', function () {
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        expect(Utils::checkPolicyOrAllow('nonExistentAbility', $report))->toBeTrue();
    });

    test('a Gate::before denial overrides a gate definition', function () {
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('manageApi', fn ($authUser, $model) => true);
        Gate::before(fn ($authUser, string $ability): ?bool => $ability === 'manageApi' ? false : null);

        expect(Utils::checkPolicyOrAllow('manageApi', $report))->toBeFalse();
    });

    test('a guest is refused by a gate definition that requires a user', function () {
        $report = CustomReport::factory()->createSimple(['creator_id' => User::factory()->create()->id]);
        auth()->logout();

        Gate::define('export', fn (User $authUser, $model) => true);

        expect(Utils::checkPolicyOrAllow('export', $report))->toBeFalse();
    });

    test('a plugin access callback overrides the default report policy', function () {
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Filament::setCurrentPanel(Filament::getPanel('test'));
        DataLensPlugin::get()->authorizeUsing('manageApi', fn ($authUser, $model) => false);

        expect(Utils::checkPolicyOrAllow('manageApi', $report))->toBeFalse();
    });
});

describe('manageSchedules Policy Authorization', function () {
    beforeEach(function () {
        config()->set('data-lens.scheduling.enabled', true);
    });

    test('schedules relation manager shows create action when policy allows', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('manageSchedules', fn ($authUser, $model) => true);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionExists('create');
    });

    test('schedules relation manager hides create action when policy denies', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('manageSchedules', fn ($authUser, $model) => false);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionHidden('create');
    });

    test('schedules relation manager shows edit action when policy allows', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
        ]);

        Gate::define('manageSchedules', fn ($authUser, $model) => true);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionVisible('edit', $schedule);
    });

    test('schedules relation manager hides edit action when policy denies', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
        ]);

        Gate::define('manageSchedules', fn ($authUser, $model) => false);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionHidden('edit', $schedule);
    });

    test('schedules relation manager shows delete action when policy allows', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        Gate::define('manageSchedules', fn ($authUser, $model) => true);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionVisible('delete', $schedule);
    });

    test('schedules relation manager hides delete action when policy denies', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        Gate::define('manageSchedules', fn ($authUser, $model) => false);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionHidden('delete', $schedule);
    });

    test('schedules relation manager shows send_now action when policy allows and schedule is active', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
        ]);

        Gate::define('manageSchedules', fn ($authUser, $model) => true);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionVisible('send_now', $schedule);
    });

    test('schedules relation manager hides send_now action when policy denies', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
        ]);

        Gate::define('manageSchedules', fn ($authUser, $model) => false);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionHidden('send_now', $schedule);
    });

    test('schedules management works without any policy defined (backward compatibility)', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Livewire::test(SchedulesRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionExists('create');
    });
});

describe('schedules page access', function () {
    beforeEach(function () {
        config()->set('data-lens.scheduling.enabled', true);
    });

    test('a user who cannot view the report cannot open its schedules page', function () {
        $creator = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $creator->id]);
        CustomReportSchedule::factory()->create(['custom_report_id' => $report->id, 'creator_id' => $creator->id]);

        $this->actingAs(User::factory()->create());

        Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
            ->assertForbidden();
    });

    test('the creator and a recipient can open the schedules page', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $creator->id]);
        $report->users()->attach($recipient->id);
        $schedule = CustomReportSchedule::factory()->create(['custom_report_id' => $report->id, 'creator_id' => $creator->id]);

        foreach ([$creator, $recipient] as $user) {
            $this->actingAs($user);

            Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
                ->assertSuccessful()
                ->assertCanSeeTableRecords([$schedule]);
        }
    });
});

describe('export Policy Authorization', function () {
    beforeEach(function () {
        config()->set('data-lens.exports.enabled', true);
    });

    test('results relation manager shows export action when policy allows', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('export', fn ($authUser, $model) => true);

        Livewire::test(ResultsRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionExists('export');
    });

    test('results relation manager hides export action when policy denies', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('export', fn ($authUser, $model) => false);

        Livewire::test(ResultsRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionHidden('export');
    });

    test('export works without any policy defined (backward compatibility)', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Livewire::test(ResultsRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->assertTableActionExists('export');
    });
});

describe('manageApi Policy Authorization', function () {
    beforeEach(function () {
        config()->set('data-lens.api.enabled', true);
        config()->set('data-lens.api.hide_auth_ui', false);
    });

    test('API tab is visible when policy allows', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('manageApi', fn ($authUser, $model) => true);

        Livewire::test(EditCustomReport::class, [
            'record' => $report->id,
        ])
            ->assertSuccessful()
            ->assertSee(__('data-lens::data-lens.tabs.api_access'));
    });

    test('API tab is hidden when policy denies', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('manageApi', fn ($authUser, $model) => false);

        Livewire::test(EditCustomReport::class, [
            'record' => $report->id,
        ])
            ->assertSuccessful()
            ->assertDontSee(__('data-lens::data-lens.tabs.api_access'));
    });

    test('API tab works without any policy defined (backward compatibility)', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Livewire::test(EditCustomReport::class, [
            'record' => $report->id,
        ])
            ->assertSuccessful()
            ->assertSee(__('data-lens::data-lens.tabs.api_access'));
    });
});

describe('summary update Policy Authorization', function () {
    beforeEach(function () {
        config()->set('data-lens.features.sharing.user_sharing_enabled', true);

        $this->creator = User::factory()->create();
        $this->viewer = User::factory()->create();

        $this->report = CustomReport::factory()->create([
            'creator_id' => $this->creator->id,
            'data_model' => User::class,
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
                ['field' => 'created_at', 'label' => 'Created At', 'type' => ColumnType::DATE->value],
            ],
        ]);

        $this->summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $this->report->id,
            'name' => 'Original Summary',
            'configuration' => [
                'grouping' => ['columns' => [['field_name' => 'created_at', 'group_by' => 'month']]],
                'aggregations' => [['id' => 'user_count', 'source_column' => 'name', 'function' => 'count', 'label' => 'User Count', 'type' => 'number']],
            ],
        ]);

        $this->report->users()->attach($this->viewer->id);

        $this->summaryComponent = fn () => Livewire::test(SummaryRelationManager::class, [
            'ownerRecord' => $this->report,
            'pageClass' => ViewCustomReport::class,
            'summaryRecord' => $this->summary,
            'summaryId' => $this->summary->id,
        ]);

        $this->forgeSummaryAction = fn (string $name, array $data = []) => ($this->summaryComponent)()
            ->set('mountedActions', [[
                'name' => $name,
                'arguments' => [],
                'context' => ['table' => true],
                'data' => $data,
            ]])
            ->call('callMountedAction');
    });

    test('summary relation manager shows edit and delete actions to a user who can update the report', function () {
        $this->actingAs($this->creator);

        ($this->summaryComponent)()
            ->assertSuccessful()
            ->assertActionVisible(TestAction::make('edit_summary')->table())
            ->assertActionVisible(TestAction::make('delete_summary')->table());
    });

    test('summary relation manager hides edit and delete actions from a user who cannot update the report', function () {
        $this->actingAs($this->viewer);

        ($this->summaryComponent)()
            ->assertSuccessful()
            ->assertActionHidden(TestAction::make('edit_summary')->table())
            ->assertActionHidden(TestAction::make('delete_summary')->table());
    });

    test('refresh data stays available to a user who cannot update the report', function () {
        $this->actingAs($this->viewer);

        ($this->summaryComponent)()
            ->assertSuccessful()
            ->assertActionVisible(TestAction::make('refresh_cache')->table());
    });

    test('a user who cannot view the report cannot use its summaries', function () {
        $this->actingAs(User::factory()->create());

        ($this->summaryComponent)()->assertForbidden();
    });

    test('an open summary is refused once the user loses view access to the report', function () {
        $this->actingAs($this->viewer);

        $component = ($this->summaryComponent)()->assertSuccessful();

        $this->report->users()->detach($this->viewer->id);

        $component->call('$refresh')->assertForbidden();
    });

    test('a forged edit_summary call is refused for a user who cannot update the report', function () {
        $this->actingAs($this->viewer);

        ($this->forgeSummaryAction)('edit_summary', ['name' => 'Renamed Summary']);

        expect($this->summary->fresh()->name)->toBe('Original Summary');
    });

    test('a forged delete_summary call is refused for a user who cannot update the report', function () {
        $this->actingAs($this->viewer);

        ($this->forgeSummaryAction)('delete_summary');

        expect($this->summary->fresh())->not->toBeNull();
    });

    test('edit_summary updates the summary for a user who can update the report', function () {
        $this->actingAs($this->creator);

        ($this->summaryComponent)()
            ->callAction(TestAction::make('edit_summary')->table(), data: ['name' => 'Renamed Summary'])
            ->assertHasNoActionErrors();

        expect($this->summary->fresh()->name)->toBe('Renamed Summary');
    });

    test('delete_summary deletes the summary for a user who can update the report', function () {
        $this->actingAs($this->creator);

        ($this->forgeSummaryAction)('delete_summary');

        expect($this->summary->fresh())->toBeNull();
    });

    test('updateSummary refuses to save for a user who cannot update the report', function () {
        $this->actingAs($this->viewer);
        $component = ($this->summaryComponent)()->instance();

        expect(fn () => (fn () => $this->updateSummary(['name' => 'Renamed Summary']))->call($component))
            ->toThrow(HttpException::class);

        expect($this->summary->fresh()->name)->toBe('Original Summary');
    });

    test('deleteSummary refuses to delete for a user who cannot update the report', function () {
        $this->actingAs($this->viewer);
        $component = ($this->summaryComponent)()->instance();

        expect(fn () => (fn () => $this->deleteSummary())->call($component))
            ->toThrow(HttpException::class);

        expect($this->summary->fresh())->not->toBeNull();
    });
});

describe('createSummary Policy Authorization', function () {
    test('add summary action is visible when policy allows', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('createSummary', fn ($authUser, $model) => true);

        Livewire::test(ViewCustomReport::class, [
            'record' => $report->id,
        ])
            ->assertSuccessful()
            ->assertActionVisible('addSummaryTable');
    });

    test('a forged addSummaryTable call is refused when createSummary is denied', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Gate::define('createSummary', fn ($authUser, $model) => false);

        Livewire::test(ViewCustomReport::class, [
            'record' => $report->id,
        ])
            ->assertActionHidden('addSummaryTable')
            ->set('mountedActions', [[
                'name' => 'addSummaryTable',
                'arguments' => [],
                'context' => [],
                'data' => [
                    'name' => 'Forged Summary',
                    'group_by_columns' => [['field_name' => 'name']],
                    'aggregations' => [['source_column' => 'name', 'function' => 'count', 'label' => 'Count']],
                ],
            ]])
            ->call('callMountedAction');

        expect($report->summaries()->count())->toBe(0);
    });
});

describe('manageApi key actions Policy Authorization', function () {
    beforeEach(function () {
        config()->set('data-lens.api.enabled', true);
        config()->set('data-lens.api.hide_auth_ui', false);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->hashedKey = hash('sha256', 'existing-key');
        $this->report = CustomReport::factory()->createSimple([
            'creator_id' => $this->user->id,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, $this->hashedKey),
        ]);

        $this->callApiKeyAction = fn (string $name) => Livewire::test(EditCustomReport::class, [
            'record' => $this->report->id,
        ])
            ->set('mountedActions', [[
                'name' => $name,
                'arguments' => [],
                'context' => ['schemaComponent' => 'form', 'recordKey' => (string) $this->report->getKey()],
                'data' => [],
            ]])
            ->call('callMountedAction');
    });

    test('generate_api_key replaces the key when manageApi is allowed', function () {
        Gate::define('manageApi', fn ($authUser, $model) => true);

        ($this->callApiKeyAction)('generate_api_key');

        expect($this->report->fresh()->getApiSettings()->apiKey)
            ->not->toBeNull()
            ->not->toBe($this->hashedKey);
    });

    test('a forged generate_api_key call is refused when manageApi is denied', function () {
        Gate::define('manageApi', fn ($authUser, $model) => false);

        ($this->callApiKeyAction)('generate_api_key');

        expect($this->report->fresh()->getApiSettings()->apiKey)->toBe($this->hashedKey);
    });

    test('revoke_api_key removes the key when manageApi is allowed', function () {
        Gate::define('manageApi', fn ($authUser, $model) => true);

        ($this->callApiKeyAction)('revoke_api_key');

        expect($this->report->fresh()->getApiSettings()->apiKey)->toBeNull();
    });

    test('a forged revoke_api_key call is refused when manageApi is denied', function () {
        Gate::define('manageApi', fn ($authUser, $model) => false);

        ($this->callApiKeyAction)('revoke_api_key');

        expect($this->report->fresh()->getApiSettings()->apiKey)->toBe($this->hashedKey);
    });
});

describe('results access', function () {
    beforeEach(function () {
        config()->set('data-lens.features.sharing.user_sharing_enabled', true);
        Gate::policy(Order::class, DenyViewAnyOrderPolicy::class);
    });

    test('a user the report is shared with keeps using results they cannot list on the data model', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'data_model' => Order::class]);
        $report->users()->attach($recipient->id);
        $this->actingAs($recipient);

        Livewire::test(ResultsRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->call('$refresh')
            ->assertSuccessful();
    });

    test('a user the report is shared with pages, sorts, searches and exports results they cannot list', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        Order::factory()->count(30)->create(['user_id' => $creator->id, 'status' => 'paid']);
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $creator->id,
            'data_model' => Order::class,
            'columns' => [['field' => 'status', 'label' => 'Status', 'type' => ColumnType::TEXT->value]],
        ]);
        $report->users()->attach($recipient->id);
        $this->actingAs($recipient);

        Livewire::test(ResultsRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])
            ->assertSuccessful()
            ->call('gotoPage', 2, 'page')
            ->assertSuccessful()
            ->call('sortTable', 'status')
            ->assertSuccessful()
            ->set('tableSearch', 'paid')
            ->assertSuccessful()
            ->mountTableAction('export')
            ->assertTableActionMounted('export');
    });

    test('a user who cannot view the report cannot use its results', function () {
        $creator = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'data_model' => Order::class]);
        $this->actingAs(User::factory()->create());

        Livewire::test(ResultsRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ])->assertForbidden();
    });
});

describe('report bulk delete', function () {
    beforeEach(function () {
        config()->set('data-lens.features.sharing.user_sharing_enabled', true);
    });

    test('bulk delete skips a report shared with the user that they may not delete', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        $shared = CustomReport::factory()->createSimple(['creator_id' => $creator->id]);
        $shared->users()->attach($recipient->id);
        $this->actingAs($recipient);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->assertCanSeeTableRecords([$shared])
            ->selectTableRecords([$shared->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        expect(CustomReport::query()->whereKey($shared->getKey())->exists())->toBeTrue()
            ->and($shared->users()->pluck('user_id')->all())->toBe([$recipient->id]);
    });

    test('bulk delete removes the user\'s own reports', function () {
        $user = User::factory()->create();
        $own = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $this->actingAs($user);

        Livewire::test(ListCustomReports::class)
            ->selectTableRecords([$own->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        expect(CustomReport::query()->whereKey($own->getKey())->exists())->toBeFalse();
    });

    test('bulk delete follows a host policy that lets the user delete reports they did not create', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        $shared = CustomReport::factory()->createSimple(['creator_id' => $creator->id]);
        $shared->users()->attach($recipient->id);
        Gate::policy(CustomReport::class, AnyoneMayDeleteCustomReportPolicy::class);
        $this->actingAs($recipient);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->selectTableRecords([$shared->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        expect(CustomReport::query()->whereKey($shared->getKey())->exists())->toBeFalse();
    });

    test('bulk delete names the reports it skipped', function () {
        $creator = User::factory()->create();
        $user = User::factory()->create();
        $first = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'name' => 'Budget <b>2026</b>']);
        $second = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'name' => 'Waitlist']);
        $first->users()->attach($user->id);
        $second->users()->attach($user->id);
        $this->actingAs($user);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->selectTableRecords([$first->getKey(), $second->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        expect(CustomReport::query()->whereKey([$first->getKey(), $second->getKey()])->count())->toBe(2)
            ->and(bulkDeleteFailureBody())->toContain('"Budget &lt;b&gt;2026&lt;/b&gt;"')
            ->toContain('"Waitlist"')
            ->not->toContain('<b>');
    });

    test('bulk delete names skipped reports when the host policy denies with its own message', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        $shared = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'name' => 'Rent roll']);
        $shared->users()->attach($recipient->id);
        Gate::policy(CustomReport::class, DenyDeleteWithMessageCustomReportPolicy::class);
        $this->actingAs($recipient);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->selectTableRecords([$shared->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        expect(CustomReport::query()->whereKey($shared->getKey())->exists())->toBeTrue()
            ->and(bulkDeleteFailureBody())->toContain('"Rent roll"');
    });

    test('bulk delete lists five skipped reports and counts the rest', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        $reports = collect(range(1, 7))->map(function (int $number) use ($creator, $recipient): CustomReport {
            $report = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'name' => "Report {$number}"]);
            $report->users()->attach($recipient->id);

            return $report;
        });
        $this->actingAs($recipient);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->selectTableRecords($reports->map->getKey()->all())
            ->callAction(TestAction::make('delete')->table()->bulk());

        $body = bulkDeleteFailureBody();

        expect($body)->toContain('and 2 more')
            ->and(substr_count($body, '"Report '))->toBe(5);
    });

    test('bulk delete deletes the allowed reports and names only the skipped ones', function () {
        $creator = User::factory()->create();
        $recipient = User::factory()->create();
        $deletable = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'name' => 'Deletable intake']);
        $kept = CustomReport::factory()->createSimple(['creator_id' => $creator->id, 'name' => 'Budget']);
        $deletable->users()->attach($recipient->id);
        $kept->users()->attach($recipient->id);
        Gate::policy(CustomReport::class, DeletableByNameCustomReportPolicy::class);
        $this->actingAs($recipient);

        Livewire::test(ListCustomReports::class)
            ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
            ->selectTableRecords([$deletable->getKey(), $kept->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $body = bulkDeleteFailureBody();

        expect(CustomReport::query()->whereKey($deletable->getKey())->exists())->toBeFalse()
            ->and(CustomReport::query()->whereKey($kept->getKey())->exists())->toBeTrue()
            ->and($body)->toContain('"Budget"')
            ->not->toContain('Deletable intake');
    });
});

function bulkDeleteFailureBody(): string
{
    app(NotificationMailbox::class)->flush();

    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    return (string) $notifications->notifications->last()?->getBody();
}

class DenyDeleteWithMessageCustomReportPolicy
{
    public function viewAny(Model $user): bool
    {
        return true;
    }

    public function view(Model $user, CustomReport $report): bool
    {
        return true;
    }

    public function deleteAny(Model $user): bool
    {
        return true;
    }

    public function delete(Model $user, CustomReport $report): Response
    {
        return Response::deny('Only the owner can delete this report.');
    }
}

class DenyViewAnyOrderPolicy
{
    public function viewAny(Model $user): bool
    {
        return false;
    }
}

class AnyoneMayDeleteCustomReportPolicy extends DefaultCustomReportPolicy
{
    public function delete(Model $user, CustomReport $report): bool
    {
        return true;
    }
}

class DeletableByNameCustomReportPolicy extends DefaultCustomReportPolicy
{
    public function delete(Model $user, CustomReport $report): bool
    {
        return str_starts_with((string) $report->name, 'Deletable');
    }
}
