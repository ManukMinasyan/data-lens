<?php

declare(strict_types=1);

namespace Padmission\DataLens\Observers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Notifications\ReportSharedWithTenantNotification;
use Padmission\DataLens\Support\Utils;
use Throwable;

class CustomReportObserver
{
    public function creating(CustomReport $report): void
    {
        if (! $report->api_uuid) {
            $report->api_uuid = (string) Str::uuid();
        }

        if (Auth::check() && ! $report->creator_id) {
            $report->creator_id = Auth::id();
        }

        if (! $report->panel_id) {
            try {
                $report->panel_id = filament()->getCurrentPanel()?->getId();
            } catch (Throwable) {
                // No panel context (e.g. seeders, tests): leave null.
            }
        }
    }

    public function saving(CustomReport $report): void
    {
        if ($report->getApiSettings()->enabled && ! $report->api_uuid) {
            $report->api_uuid = (string) Str::uuid();
        }
    }

    /**
     * A report saved with tenant sharing already on reaches the tenant the
     * same way as one switched on later, so its members get the same notice.
     */
    public function created(CustomReport $report): void
    {
        if (! (bool) $report->shared_with_tenant) {
            return;
        }

        $this->announceTenantShare($report);
    }

    public function updated(CustomReport $report): void
    {
        if (! $report->wasChanged('shared_with_tenant')) {
            return;
        }

        if ((bool) $report->getOriginal('shared_with_tenant')) {
            return;
        }

        if (! (bool) $report->shared_with_tenant) {
            return;
        }

        $this->announceTenantShare($report);
    }

    private function announceTenantShare(CustomReport $report): void
    {
        if (Utils::isAutoShareWithTenant()) {
            return;
        }

        if ($report->tenant_share_announced_at !== null) {
            return;
        }

        if (! $this->hasEnabledChannels()) {
            return;
        }

        $this->notifyTenantMembers($report);
    }

    private function hasEnabledChannels(): bool
    {
        return (bool) config('data-lens.features.sharing.notifications.tenant_database', true)
            || (bool) config('data-lens.features.sharing.notifications.tenant_email', false);
    }

    private function notifyTenantMembers(CustomReport $report): void
    {
        $query = $report->tenantMembers();

        if (! $query instanceof Builder) {
            return;
        }

        // Hosts limit who can be picked for a share (inactive or external accounts, say); the same people should not be told about a tenant share.
        // The filter's query is used as a subquery so its own conditions (an orWhere, a join, a fresh query) cannot widen the tenant limit.
        $filterClass = config('data-lens.features.sharing.user_selection.filter_query');
        if ($filterClass && class_exists($filterClass)) {
            $userModel = config('data-lens.user_model');
            $userKey = (new $userModel)->getQualifiedKeyName();
            $filtered = app($filterClass)($userModel::query(), $report);
            $query->whereIn($userKey, $filtered->reorder()->select($userKey));
        }

        $recipients = $query->get();

        if ($recipients->isEmpty()) {
            return;
        }

        $notificationClass = config(
            'data-lens.features.sharing.notifications.tenant_notification_class',
            ReportSharedWithTenantNotification::class,
        );

        if (! $this->claimAnnouncement($report)) {
            return;
        }

        try {
            Notification::send($recipients, new $notificationClass($report));
        } catch (Throwable $exception) {
            $this->releaseAnnouncement($report);

            throw $exception;
        }
    }

    /**
     * A report is announced to its tenant once. The conditional update is the claim, so when two
     * saves turn sharing on at the same time only the one that sets the marker sends the notice.
     */
    private function claimAnnouncement(CustomReport $report): bool
    {
        $announcedAt = $report->freshTimestamp();

        $claimed = $report->newQueryWithoutScopes()
            ->whereKey($report->getKey())
            ->whereNull('tenant_share_announced_at')
            ->toBase()
            ->update(['tenant_share_announced_at' => $announcedAt]) === 1;

        if ($claimed) {
            $report->setAttribute('tenant_share_announced_at', $announcedAt);
            $report->syncOriginalAttribute('tenant_share_announced_at');
        }

        return $claimed;
    }

    private function releaseAnnouncement(CustomReport $report): void
    {
        $report->newQueryWithoutScopes()
            ->whereKey($report->getKey())
            ->toBase()
            ->update(['tenant_share_announced_at' => null]);

        $report->setAttribute('tenant_share_announced_at', null);
        $report->syncOriginalAttribute('tenant_share_announced_at');
    }
}
