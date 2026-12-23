<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Contracts\UserFilterContract;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Notifications\ReportSharedWithTenantNotification;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Database\Factories\TenantFactory;
use Padmission\DataLens\Tests\Database\Factories\UserFactory;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    Notification::fake();
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);
    config()->set('data-lens.features.sharing.auto_share_with_tenant', false);
});

function makeReport(int $tenantId, int $creatorId, bool $sharedWithTenant): CustomReport
{
    $report = (new CustomReportFactory)->createSimple([
        'creator_id' => $creatorId,
    ]);
    $report->forceFill([
        'tenant_id' => $tenantId,
        'shared_with_tenant' => $sharedWithTenant,
    ])->save();

    return $report->fresh();
}

it('notifies tenant members when shared_with_tenant flips false to true', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
    Notification::assertNotSentTo($creator, ReportSharedWithTenantNotification::class);
});

function createReportSharedWithTenant(int $tenantId, int $creatorId, bool $sharedWithTenant): CustomReport
{
    $report = new CustomReport;
    $report->forceFill([
        'name' => 'Created shared',
        'data_model' => User::class,
        'columns' => [],
        'filters' => [],
        'creator_id' => $creatorId,
        'tenant_id' => $tenantId,
        'shared_with_tenant' => $sharedWithTenant,
    ])->save();

    return $report;
}

it('notifies tenant members when a report is created already shared with the tenant', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $otherTenantMember = (new UserFactory)->create(['tenant_id' => (new TenantFactory)->create()->id]);

    createReportSharedWithTenant($tenant->id, $creator->id, sharedWithTenant: true);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
    Notification::assertNotSentTo([$creator, $otherTenantMember], ReportSharedWithTenantNotification::class);
});

it('does not notify when a report is created without tenant sharing', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    createReportSharedWithTenant($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::assertNothingSent();
});

it('does not notify when a report is created shared because auto-share is on', function (): void {
    config()->set('data-lens.features.sharing.auto_share_with_tenant', true);

    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    createReportSharedWithTenant($tenant->id, $creator->id, sharedWithTenant: true);

    Notification::assertNothingSent();
});

it('does not notify on flip true to false', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: true);

    Notification::fake();
    $report->update(['shared_with_tenant' => false]);

    Notification::assertNothingSent();
});

it('does not notify when auto-share is on', function (): void {
    config()->set('data-lens.features.sharing.auto_share_with_tenant', true);

    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    Notification::fake();
    makeReport($tenant->id, $creator->id, sharedWithTenant: true);

    Notification::assertNothingSent();
});

it('does not notify on subsequent saves that do not change shared_with_tenant', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: true);

    Notification::fake();
    $report->update(['name' => 'renamed']);

    Notification::assertNothingSent();
});

it('skips notification when both database and mail channels are disabled', function (): void {
    config()->set('data-lens.features.sharing.notifications.tenant_database', false);
    config()->set('data-lens.features.sharing.notifications.tenant_email', false);

    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertNothingSent();
});

it('still notifies tenant members when the creator has been nulled', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);
    $report->forceFill(['creator_id' => null])->save();

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
});

it('only notifies tenant members the configured user filter lets through', function (): void {
    config()->set('data-lens.features.sharing.user_selection.filter_query', VerifiedTenantMembersFilter::class);

    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $verified = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $unverified = (new UserFactory)->unverified()->create(['tenant_id' => $tenant->id]);
    $otherTenantMember = (new UserFactory)->create(['tenant_id' => (new TenantFactory)->create()->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($verified, ReportSharedWithTenantNotification::class);
    Notification::assertNotSentTo([$creator, $unverified, $otherTenantMember], ReportSharedWithTenantNotification::class);
});

it('keeps the tenant and creator limits when the filter builds a fresh query', function (): void {
    config()->set('data-lens.features.sharing.user_selection.filter_query', FreshQueryVerifiedUsersFilter::class);

    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $otherTenantMember = (new UserFactory)->create(['tenant_id' => (new TenantFactory)->create()->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
    Notification::assertNotSentTo([$creator, $otherTenantMember], ReportSharedWithTenantNotification::class);
});

it('keeps the tenant and creator limits when the filter ends with an orWhere', function (): void {
    config()->set('data-lens.features.sharing.user_selection.filter_query', VerifiedOrNamedUsersFilter::class);

    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $verifiedOtherTenantMember = (new UserFactory)->create(['tenant_id' => (new TenantFactory)->create()->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
    Notification::assertNotSentTo([$creator, $verifiedOtherTenantMember], ReportSharedWithTenantNotification::class);
});

it('notifies when the filter orders by a column alias it selected', function (): void {
    config()->set('data-lens.features.sharing.user_selection.filter_query', AliasOrderedUsersFilter::class);

    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
});

class VerifiedTenantMembersFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        return $query->whereNotNull('email_verified_at');
    }
}

class FreshQueryVerifiedUsersFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        return $query->getModel()->newQuery()->whereNotNull('email_verified_at');
    }
}

class VerifiedOrNamedUsersFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        return $query->whereNotNull('email_verified_at')->orWhere('name', 'Service');
    }
}

class AliasOrderedUsersFilter implements UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder
    {
        return $query->select('users.*')->selectRaw('users.email as contact_email')->orderBy('contact_email');
    }
}

it('announces a report to its tenant only the first time it is shared', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);
    $report->update(['shared_with_tenant' => false]);
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentToTimes($colleague, ReportSharedWithTenantNotification::class, 1);
    expect($report->fresh()->tenant_share_announced_at)->not->toBeNull();
});

it('does not announce again when a report created already shared is turned off and on', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = createReportSharedWithTenant($tenant->id, $creator->id, sharedWithTenant: true);
    $report->update(['shared_with_tenant' => false]);
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentToTimes($colleague, ReportSharedWithTenantNotification::class, 1);
});

it('keeps a report unannounced when nobody else is in the tenant to tell', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    expect($report->fresh()->tenant_share_announced_at)->toBeNull();

    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $report->update(['shared_with_tenant' => false]);
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
});

it('keeps a report without a tenant unannounced', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);
    $report->forceFill(['tenant_id' => null])->saveQuietly();

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertNothingSent();
    expect($report->fresh()->tenant_share_announced_at)->toBeNull();
});

it('keeps a report unannounced when auto-share is on', function (): void {
    config()->set('data-lens.features.sharing.auto_share_with_tenant', true);
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertNothingSent();
    expect($report->fresh()->tenant_share_announced_at)->toBeNull();
});

it('announces a report shared while both tenant channels were off once a channel is back on', function (): void {
    config()->set('data-lens.features.sharing.notifications.tenant_database', false);
    config()->set('data-lens.features.sharing.notifications.tenant_email', false);
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    expect($report->fresh()->tenant_share_announced_at)->toBeNull();

    config()->set('data-lens.features.sharing.notifications.tenant_database', true);
    $report->update(['shared_with_tenant' => false]);
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentToTimes($colleague, ReportSharedWithTenantNotification::class, 1);
});

it('does not announce when another save already claimed the announcement', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);
    CustomReport::query()->whereKey($report->getKey())->toBase()->update(['tenant_share_announced_at' => now()]);

    Notification::fake();
    $report->update(['shared_with_tenant' => true]);

    Notification::assertNothingSent();
});

it('releases the announcement when the notice cannot be sent, so a later share retries', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $colleague = (new UserFactory)->create(['tenant_id' => $tenant->id]);

    $report = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    config()->set('data-lens.features.sharing.notifications.tenant_notification_class', UnsendableTenantShareNotification::class);
    Notification::fake();

    expect(fn () => $report->update(['shared_with_tenant' => true]))->toThrow(RuntimeException::class);
    expect($report->fresh()->tenant_share_announced_at)->toBeNull();

    config()->set('data-lens.features.sharing.notifications.tenant_notification_class', ReportSharedWithTenantNotification::class);
    $report = $report->fresh();
    $report->update(['shared_with_tenant' => false]);
    $report->update(['shared_with_tenant' => true]);

    Notification::assertSentTo($colleague, ReportSharedWithTenantNotification::class);
});

it('marks reports that were already shared as announced when the column is added', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $shared = makeReport($tenant->id, $creator->id, sharedWithTenant: true);
    $private = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    $table = config('data-lens.table_names.custom_reports');
    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('tenant_share_announced_at'));

    (require __DIR__ . '/../../database/migrations/10_add_tenant_share_announced_at_to_custom_reports_table.php')->up();

    expect($shared->fresh()->tenant_share_announced_at)->not->toBeNull()
        ->and($private->fresh()->tenant_share_announced_at)->toBeNull();
});

it('marks the reports a failed backfill missed when the migration runs again', function (): void {
    $tenant = (new TenantFactory)->create();
    $creator = (new UserFactory)->create(['tenant_id' => $tenant->id]);
    $missed = makeReport($tenant->id, $creator->id, sharedWithTenant: true);
    $alreadyMarked = makeReport($tenant->id, $creator->id, sharedWithTenant: true);
    $private = makeReport($tenant->id, $creator->id, sharedWithTenant: false);

    $markedAt = now()->subYear()->startOfSecond();
    CustomReport::query()->whereKey($missed->getKey())->toBase()->update(['tenant_share_announced_at' => null]);
    CustomReport::query()->whereKey($alreadyMarked->getKey())->toBase()->update(['tenant_share_announced_at' => $markedAt]);

    (require __DIR__ . '/../../database/migrations/10_add_tenant_share_announced_at_to_custom_reports_table.php')->up();

    expect($missed->fresh()->tenant_share_announced_at)->not->toBeNull()
        ->and($alreadyMarked->fresh()->tenant_share_announced_at->equalTo($markedAt))->toBeTrue()
        ->and($private->fresh()->tenant_share_announced_at)->toBeNull();
});

class UnsendableTenantShareNotification extends ReportSharedWithTenantNotification
{
    public function __construct(CustomReport $report)
    {
        throw new RuntimeException('The queue is unavailable.');
    }
}
