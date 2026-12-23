<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Policies\PartialHostCustomReportPolicy;
use Padmission\DataLens\Tests\Fixtures\Policies\ViewAndUpdateCustomReportPolicy;
use Padmission\DataLens\Tests\Fixtures\Policies\ViewAnyOnlyCustomReportPolicy;
use Padmission\DataLens\Tests\Fixtures\Policies\ViewOnlyCustomReportPolicy;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config()->set('data-lens.exports.enabled', true);
});

it('lets a shared viewer export a report they can view', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);

    expect(Utils::canExport($report->fresh()))->toBeTrue();
});

it('denies export to a user who cannot view the report', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    $this->actingAs($stranger);

    expect(Utils::canExport($report))->toBeFalse();
});

it('still honours a host Gate::define for export, manageApi and manageSchedules', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);

    $user = User::factory()->create();
    $this->actingAs($user);
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    Gate::define('export', fn ($u, $m) => false);
    Gate::define('manageApi', fn ($u, $m) => false);
    Gate::define('manageSchedules', fn ($u, $m) => false);

    expect(Utils::canExport($report))->toBeFalse()
        ->and(Utils::canManageApi($report))->toBeFalse()
        ->and(Utils::canManageSchedules($report))->toBeFalse();
});

it('honours a Gate response denial rather than casting it to true', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);

    $user = User::factory()->create();
    $this->actingAs($user);
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    Gate::define('export', fn ($u, $m) => Response::deny('nope'));
    Gate::define('manageApi', fn ($u, $m) => Response::deny('nope'));
    Gate::define('manageSchedules', fn ($u, $m) => Response::deny('nope'));

    expect(Utils::canExport($report))->toBeFalse()
        ->and(Utils::canManageApi($report))->toBeFalse()
        ->and(Utils::canManageSchedules($report))->toBeFalse();
});

it('honours a plugin authorizeUsing response denial', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    Filament::setCurrentPanel('admin');
    Filament::getCurrentPanel()
        ->getPlugin('data-lens')
        ->authorizeUsing('useAggregation', fn ($u, $m) => Response::deny('nope'));

    expect(Utils::canUseAggregation($report))->toBeFalse();
});

it('still honours plugin authorizeUsing callbacks for export, manageApi and manageSchedules', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);

    $user = User::factory()->create();
    $this->actingAs($user);
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    Filament::setCurrentPanel('admin');
    Filament::getCurrentPanel()
        ->getPlugin('data-lens')
        ->authorizeUsing('export', fn ($u, $m) => false)
        ->authorizeUsing('manageApi', fn ($u, $m) => false)
        ->authorizeUsing('manageSchedules', fn ($u, $m) => false);

    expect(Utils::canExport($report))->toBeFalse()
        ->and(Utils::canManageApi($report))->toBeFalse()
        ->and(Utils::canManageSchedules($report))->toBeFalse();
});

it('lets shared viewers export but leaves API and schedule management to the creator under the default policy', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);

    expect(Utils::canExport($report->fresh()))->toBeTrue()
        ->and(Utils::canManageApi($report->fresh()))->toBeFalse()
        ->and(Utils::canManageSchedules($report->fresh()))->toBeFalse();

    $this->actingAs($owner);

    expect(Utils::canExport($report->fresh()))->toBeTrue()
        ->and(Utils::canManageApi($report->fresh()))->toBeTrue()
        ->and(Utils::canManageSchedules($report->fresh()))->toBeTrue();
});

it('denies export, API and schedule management to a user who cannot view the report', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);

    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    $this->actingAs($stranger);

    expect(Utils::canExport($report))->toBeFalse()
        ->and(Utils::canManageApi($report))->toBeFalse()
        ->and(Utils::canManageSchedules($report))->toBeFalse();
});

it('still allows API management on the create page, before a report exists', function (): void {
    config()->set('data-lens.api.enabled', true);

    $this->actingAs(User::factory()->create());

    expect(Utils::canManageApi(null))->toBeTrue();
});

it('denies share, createSummary, and useAggregation when the user cannot view the report', function (): void {
    config()->set('data-lens.features.sharing.user_sharing_enabled', true);
    config()->set('data-lens.features.aggregation.columns_enabled', true);

    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    $this->actingAs($stranger);

    expect(Utils::canShare($report))->toBeFalse()
        ->and(Utils::canCreateSummary($report))->toBeFalse()
        ->and(Utils::canUseAggregation($report))->toBeFalse();
});

it('honours plugin authorizeUsing callback for view when no view policy method exists', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    Gate::policy(CustomReport::class, ViewAnyOnlyCustomReportPolicy::class);

    Filament::setCurrentPanel('admin');
    Filament::getCurrentPanel()
        ->getPlugin('data-lens')
        ->authorizeUsing('view', fn ($u, $m): bool => $u->id === $stranger->id);

    $this->actingAs($stranger);

    expect(Utils::userCanViewReport($report))->toBeTrue();
});

it('falls back to schedule and update when a host policy does not define the Data Lens management abilities', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, PartialHostCustomReportPolicy::class);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);

    expect(Utils::canManageSchedules($report->fresh()))->toBeFalse()
        ->and(Utils::canManageApi($report->fresh()))->toBeFalse()
        ->and(Utils::canCreateSummary($report->fresh()))->toBeFalse()
        ->and(Utils::canExport($report->fresh()))->toBeTrue();

    $this->actingAs($owner);

    expect(Utils::canManageSchedules($report->fresh()))->toBeTrue()
        ->and(Utils::canManageApi($report->fresh()))->toBeTrue()
        ->and(Utils::canCreateSummary($report->fresh()))->toBeTrue();
});

it('lets only the creator add summaries under the default policy', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);
    expect(Utils::canCreateSummary($report->fresh()))->toBeFalse();

    $this->actingAs($owner);
    expect(Utils::canCreateSummary($report->fresh()))->toBeTrue();
});

it('still lets a host gate or plugin callback grant summary and schedule management to viewers', function (): void {
    config()->set('data-lens.scheduling.enabled', true);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    Gate::define('createSummary', fn ($user, $model): bool => true);
    Filament::setCurrentPanel('admin');
    Filament::getCurrentPanel()
        ->getPlugin('data-lens')
        ->authorizeUsing('manageSchedules', fn ($u, $m): bool => true);

    $this->actingAs($viewer);

    expect(Utils::canCreateSummary($report->fresh()))->toBeTrue()
        ->and(Utils::canManageSchedules($report->fresh()))->toBeTrue();
});

it('honours a Gate::before denial on a fallback ability', function (): void {
    config()->set('data-lens.scheduling.enabled', true);

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'schedule' ? false : null);

    $this->actingAs($owner);

    expect(Utils::canManageSchedules($report->fresh()))->toBeFalse();
});

it('leaves management to the creator when nothing answers the ability or its fallbacks', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, ViewOnlyCustomReportPolicy::class);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);

    expect(Utils::canCreateSummary($report->fresh()))->toBeFalse()
        ->and(Utils::canManageApi($report->fresh()))->toBeFalse()
        ->and(Utils::canManageSchedules($report->fresh()))->toBeFalse()
        ->and(Utils::canExport($report->fresh()))->toBeTrue();

    $this->actingAs($owner);

    expect(Utils::canCreateSummary($report->fresh()))->toBeTrue()
        ->and(Utils::canManageApi($report->fresh()))->toBeTrue()
        ->and(Utils::canManageSchedules($report->fresh()))->toBeTrue();
});

it('lets the creator schedule under a host policy that defines update but not schedule', function (): void {
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, ViewAndUpdateCustomReportPolicy::class);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);
    expect(Utils::canManageSchedules($report->fresh()))->toBeFalse();

    $this->actingAs($owner);
    expect(Utils::canManageSchedules($report->fresh()))->toBeTrue();
});

it('follows update for scheduling when the host policy grants update beyond the creator', function (): void {
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, ViewOnlyCustomReportPolicy::class);
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'update' ? true : null);

    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($editor);

    $this->actingAs($editor);

    expect(Utils::canManageSchedules($report->fresh()))->toBeTrue();
});

it('lets Gate::before answer a fallback ability no policy defines', function (): void {
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, ViewAndUpdateCustomReportPolicy::class);

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $this->actingAs($owner);

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'schedule' ? false : null);
    expect(Utils::canManageSchedules($report->fresh()))->toBeFalse();
});

it('lets a Gate::before denial win over a plugin authorizeUsing grant', function (): void {
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, ViewAndUpdateCustomReportPolicy::class);

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $this->actingAs($owner);

    Filament::setCurrentPanel('admin');
    Filament::getCurrentPanel()
        ->getPlugin('data-lens')
        ->authorizeUsing('schedule', fn ($u, $m): bool => true);

    expect(Utils::canManageSchedules($report->fresh()))->toBeTrue();

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'schedule' ? false : null);

    expect(Utils::canManageSchedules($report->fresh()))->toBeFalse();
});

it('lets a Gate::before super-admin grant an undefined management ability', function (): void {
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, ViewOnlyCustomReportPolicy::class);

    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($admin);

    Gate::before(fn ($user): ?bool => $user->is($admin) ? true : null);
    $this->actingAs($admin);

    expect(Utils::canManageSchedules($report->fresh()))->toBeTrue();
});

it('honours a Gate::before view denial when no view policy method exists', function (): void {
    config()->set('data-lens.exports.enabled', true);
    Gate::policy(CustomReport::class, ViewAnyOnlyCustomReportPolicy::class);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);
    expect(Utils::userCanViewReport($report->fresh()))->toBeTrue();

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'view' ? false : null);

    expect(Utils::userCanViewReport($report->fresh()))->toBeFalse()
        ->and(Utils::canExport($report->fresh()))->toBeFalse();
});

it('lets a plugin authorizeUsing callback decide ahead of a Gate::after hook', function (): void {
    Gate::policy(CustomReport::class, ViewAnyOnlyCustomReportPolicy::class);

    $owner = User::factory()->create();
    $manager = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    Filament::setCurrentPanel('admin');
    Filament::getCurrentPanel()
        ->getPlugin('data-lens')
        ->authorizeUsing('view', fn ($user, $model): bool => $model->creator_id === $user->id);

    Gate::after(fn ($user): bool => $user->is($manager));

    $this->actingAs($manager);

    expect(Utils::userCanViewReport($report->fresh()))->toBeFalse();
});

it('lets a Gate::after hook answer when the plugin callback does not', function (): void {
    Gate::policy(CustomReport::class, ViewAnyOnlyCustomReportPolicy::class);

    $owner = User::factory()->create();
    $manager = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    Filament::setCurrentPanel('admin');
    Filament::getCurrentPanel()
        ->getPlugin('data-lens')
        ->authorizeUsing('view', fn ($user, $model): ?bool => null);

    Gate::after(fn ($user): ?bool => $user->is($manager) ? true : null);

    $this->actingAs($manager);

    expect(Utils::userCanViewReport($report->fresh()))->toBeTrue();
});

it('leaves sharing to the creator under a host policy without share()', function (): void {
    config()->set('data-lens.features.sharing.user_sharing_enabled', true);
    Gate::policy(CustomReport::class, ViewAndUpdateCustomReportPolicy::class);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    $this->actingAs($viewer);
    expect(Utils::checkPolicyOrAllow('share', $report->fresh()))->toBeFalse();

    $this->actingAs($owner);
    expect(Utils::checkPolicyOrAllow('share', $report->fresh()))->toBeTrue();
});

it('asks the fallback abilities before a Gate::after hook', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);

    $owner = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $this->actingAs($owner);

    // A common "super admins only" after hook: false for everyone else.
    Gate::after(fn ($user): bool => false);

    expect(Utils::canManageSchedules($report->fresh()))->toBeTrue()
        ->and(Utils::canManageApi($report->fresh()))->toBeTrue()
        ->and(Utils::canCreateSummary($report->fresh()))->toBeTrue()
        ->and(Utils::canExport($report->fresh()))->toBeTrue();
});

it('never calls a host Gate::define of the same name with a schedule model', function (): void {
    $owner = User::factory()->create();
    $this->actingAs($owner);

    // A host's own `update` gate, typed for a different model.
    Gate::define('update', fn ($user, CustomReport $report): bool => true);
    Gate::define('viewAny', fn ($user, string $class): bool => $class === CustomReport::class);

    $schedule = new CustomReportSchedule;

    expect(Utils::scheduleModelAllows('update', $schedule))->toBeTrue()
        ->and(Utils::scheduleModelAllows('viewAny'))->toBeTrue();
});

it('never calls a host Gate::define for a fallback ability', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);
    Gate::policy(CustomReport::class, ViewOnlyCustomReportPolicy::class);

    // A host's own gates, typed for another model: calling one with a report is a TypeError.
    Gate::define('update', fn ($user, CustomReportSchedule $model): bool => true);
    Gate::define('schedule', fn ($user, CustomReportSchedule $model): bool => true);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($viewer);

    foreach ([[$owner, true], [$viewer, false]] as [$user, $expected]) {
        $this->actingAs($user);

        expect(Utils::canShare($report->fresh()))->toBe($expected)
            ->and(Utils::canManageSchedules($report->fresh()))->toBe($expected)
            ->and(Utils::canManageApi($report->fresh()))->toBe($expected)
            ->and(Utils::canCreateSummary($report->fresh()))->toBe($expected);
    }
});

it('never lets a boolean Gate::after hook lock a non-admin creator out', function (): void {
    config()->set('data-lens.scheduling.enabled', true);
    config()->set('data-lens.exports.enabled', true);

    $creator = User::factory()->create();
    $admin = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $creator->id]);

    Gate::after(fn ($user): bool => $user->is($admin));
    $this->actingAs($creator);

    expect(Utils::checkPolicyOrAllow('replicate', $report->fresh()))->toBeTrue()
        ->and(Utils::checkPolicyOrAllow('useAggregation', $report->fresh()))->toBeTrue()
        ->and(Utils::checkPolicyOrAllow('leave', $report->fresh()))->toBeTrue()
        ->and(Utils::scheduleModelAllows('viewAny'))->toBeTrue()
        ->and(Utils::canManageSchedules($report->fresh()))->toBeTrue()
        ->and(Utils::canExport($report->fresh()))->toBeTrue();
});

it('falls back to report access for view under a boolean Gate::after hook and no view policy', function (): void {
    Gate::policy(CustomReport::class, ViewAnyOnlyCustomReportPolicy::class);

    $creator = User::factory()->create();
    $admin = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $creator->id]);

    Gate::after(fn ($user): bool => $user->is($admin));
    $this->actingAs($creator);

    expect(Utils::userCanViewReport($report->fresh()))->toBeTrue();
});

it('still honours a Gate::before denial of a schedule model ability', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Gate::before(fn ($u, string $ability): ?bool => $ability === 'viewAny' ? false : null);

    expect(Utils::scheduleModelAllows('viewAny'))->toBeFalse();
});
