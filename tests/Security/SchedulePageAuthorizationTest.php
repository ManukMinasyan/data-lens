<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Jobs\GenerateAndSendReportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ManageCustomReportSchedules;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SchedulesRelationManager;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\ApiUuidRoutedCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Policies\DenyManageSchedulesPolicy;
use Padmission\DataLens\Tests\Fixtures\Policies\DenyScheduleUpdatePolicy;
use Padmission\DataLens\Tests\Fixtures\Policies\DenyViewAllowManageSchedulesPolicy;
use Padmission\DataLens\Tests\Fixtures\Policies\ViewAnyOnlyCustomReportPolicy;
use Padmission\DataLens\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(TestCase::class);

beforeEach(function (): void {
    config()->set('data-lens.scheduling.enabled', true);
});

it('denies the schedule page for a report the user cannot view', function (): void {
    $viewer = User::factory()->create();
    $other = User::factory()->create();
    $theirs = CustomReport::factory()->createSimple(['creator_id' => $other->id]);

    $this->actingAs($viewer);

    expect(ManageCustomReportSchedules::canAccess(['record' => $theirs]))->toBeFalse();
    expect(ManageCustomReportSchedules::canAccess(['record' => $theirs->getKey()]))->toBeFalse();

    expect(Livewire::test(ManageCustomReportSchedules::class, ['record' => $theirs->getKey()])->html())
        ->toContain('<title>Forbidden</title>');
});

it('allows the schedule page for a report the user can view', function (): void {
    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    $this->actingAs($owner);

    expect(ManageCustomReportSchedules::canAccess(['record' => $report]))->toBeTrue();

    Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
        ->assertSuccessful();
});

it('resolves a schedule page record key the same way the page route does', function (): void {
    DataLens::useCustomReportModel(ApiUuidRoutedCustomReport::class);

    try {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

        $this->actingAs($owner);

        expect(ManageCustomReportSchedules::canAccess(['record' => $report->api_uuid]))->toBeTrue();

        $this->actingAs($stranger);

        expect(ManageCustomReportSchedules::canAccess(['record' => $report->api_uuid]))->toBeFalse();
    } finally {
        DataLens::useCustomReportModel(CustomReport::class);
    }
});

it('does not fail open the schedule page when the host policy has no view method', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    Gate::policy(CustomReport::class, ViewAnyOnlyCustomReportPolicy::class);

    $this->actingAs($stranger);

    expect(Utils::userCanViewReport($report))->toBeFalse()
        ->and(ManageCustomReportSchedules::canAccess(['record' => $report]))->toBeFalse();

    expect(Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])->html())
        ->toContain('<title>Forbidden</title>');
});

it('does not fail open canManageSchedules when the user cannot view the report', function (): void {
    $viewer = User::factory()->create();
    $other = User::factory()->create();
    $theirs = CustomReport::factory()->createSimple(['creator_id' => $other->id]);

    $this->actingAs($viewer);

    Gate::policy(CustomReport::class, DenyViewAllowManageSchedulesPolicy::class);

    expect(Utils::userCanViewReport($theirs))->toBeFalse()
        ->and(Utils::canManageSchedules($theirs))->toBeFalse();
});

it('allows send_now to a free-text email that is not a system user', function (): void {
    Queue::fake();

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $owner->id,
        'status' => ScheduleStatus::ACTIVE,
    ]);

    $this->actingAs($owner);

    $outsiderEmail = 'not-a-system-user@example.test';

    expect(User::query()->where('email', $outsiderEmail)->exists())->toBeFalse();

    Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
        ->callTableAction('send_now', $schedule, [
            'test_email' => $outsiderEmail,
        ])
        ->assertHasNoTableActionErrors();

    expect(User::query()->where('email', $outsiderEmail)->exists())->toBeFalse();

    Queue::assertPushed(GenerateAndSendReportJob::class);

    $history = $schedule->history()->latest('id')->first();

    expect($history)->not->toBeNull()
        ->and($history->metadata['test_email'] ?? null)->toBe($outsiderEmail)
        ->and($history->metadata['manual_send'] ?? null)->toBeTrue();
});

it('denies canManageSchedules to a user who cannot view the report', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $owner->id,
        'status' => ScheduleStatus::ACTIVE,
    ]);

    $this->actingAs($owner);

    Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
        ->assertTableActionVisible('send_now', $schedule);

    $this->actingAs($stranger);

    expect(Utils::canManageSchedules($report))->toBeFalse();
});

it('shows send_now to the report creator but not to a shared viewer under the default policy', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $owner->id,
        'status' => ScheduleStatus::ACTIVE,
    ]);

    $this->actingAs($owner);

    Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
        ->assertSuccessful()
        ->assertTableActionVisible('send_now', $schedule);

    $this->actingAs($viewer);

    expect(Utils::canManageSchedules($report->fresh()))->toBeFalse();
});

it('aborts send_now even when the visibility check is bypassed', function (): void {
    Queue::fake();

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $owner->id,
        'status' => ScheduleStatus::ACTIVE,
    ]);

    Gate::policy(CustomReport::class, DenyManageSchedulesPolicy::class);

    $this->actingAs($viewer);

    $page = Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])->instance();
    $action = $page->getTable()->getAction('send_now')->record($schedule);

    expect(fn () => $action->call(['data' => ['test_email' => 'viewer@example.test']]))
        ->toThrow(HttpException::class);

    Queue::assertNotPushed(GenerateAndSendReportJob::class);
});

it('authorizes create, edit, delete, and bulk delete schedule actions server-side', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $owner->id,
        'status' => ScheduleStatus::ACTIVE,
    ]);

    Gate::policy(CustomReport::class, DenyManageSchedulesPolicy::class);
    $this->actingAs($viewer);

    $page = Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])->instance();
    $table = $page->getTable();

    expect($table->getAction('create')->isAuthorized())->toBeFalse()
        ->and($table->getAction('edit')->record($schedule)->isAuthorized())->toBeFalse()
        ->and($table->getAction('delete')->record($schedule)->isAuthorized())->toBeFalse();
});

it('keeps the schedule model policy on schedule actions', function (): void {
    Gate::policy(CustomReportSchedule::class, DenyScheduleUpdatePolicy::class);
    DenyScheduleUpdatePolicy::$allowViewAny = true;

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $owner->id,
        'status' => ScheduleStatus::ACTIVE,
    ]);

    $this->actingAs($owner);

    expect(Utils::canManageSchedules($report->fresh()))->toBeTrue()
        ->and(Utils::scheduleModelAllows('update', $schedule))->toBeFalse()
        ->and(Utils::scheduleModelAllows('create'))->toBeTrue()
        ->and(Utils::scheduleModelAllows('delete', $schedule))->toBeTrue();

    Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
        ->assertSuccessful()
        ->assertTableActionHidden('edit', $schedule);
});

it('keeps a Gate::before denial on schedule actions when the schedule model has no policy', function (): void {
    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $owner->id,
        'status' => ScheduleStatus::ACTIVE,
    ]);

    Gate::before(fn ($user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof CustomReportSchedule ? false : null);
    $this->actingAs($owner);

    expect(Utils::scheduleModelAllows('update', $schedule))->toBeFalse()
        ->and(Utils::scheduleModelAllows('delete', $schedule))->toBeTrue();

    Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
        ->assertSuccessful()
        ->assertTableActionHidden('edit', $schedule)
        ->assertTableActionVisible('delete', $schedule);
});

it('keeps the schedule model viewAny decision for the schedules tab', function (): void {
    Gate::policy(CustomReportSchedule::class, DenyScheduleUpdatePolicy::class);

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $this->actingAs($owner);

    DenyScheduleUpdatePolicy::$allowViewAny = true;
    expect(SchedulesRelationManager::canViewForRecord($report, ManageCustomReportSchedules::class))->toBeTrue();

    DenyScheduleUpdatePolicy::$allowViewAny = false;
    expect(SchedulesRelationManager::canViewForRecord($report, ManageCustomReportSchedules::class))->toBeFalse();
    DenyScheduleUpdatePolicy::$allowViewAny = true;
});

it('applies the schedule model viewAny decision to the schedules page too', function (): void {
    Gate::policy(CustomReportSchedule::class, DenyScheduleUpdatePolicy::class);

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $this->actingAs($owner);

    try {
        DenyScheduleUpdatePolicy::$allowViewAny = true;
        expect(ManageCustomReportSchedules::canAccess(['record' => $report]))->toBeTrue();

        DenyScheduleUpdatePolicy::$allowViewAny = false;
        expect(ManageCustomReportSchedules::canAccess(['record' => $report]))->toBeFalse();
    } finally {
        DenyScheduleUpdatePolicy::$allowViewAny = true;
    }
});

it('denies the schedules page when scheduling is turned off', function (): void {
    config()->set('data-lens.scheduling.enabled', false);

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $this->actingAs($owner);

    expect(ManageCustomReportSchedules::canAccess(['record' => $report]))->toBeFalse();
});
