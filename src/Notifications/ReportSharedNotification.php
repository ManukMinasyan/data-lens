<?php

declare(strict_types=1);

namespace Padmission\DataLens\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Support\Utils;

class ReportSharedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public CustomReport $report,
        public Model $sharedBy
    ) {}

    public function via($notifiable): array
    {
        $channels = [];

        if (config('data-lens.features.sharing.notifications.database', true)) {
            $channels[] = 'database';
        }

        if (config('data-lens.features.sharing.notifications.email', true)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toDatabase($notifiable): array
    {
        return [
            'report_id' => $this->report->id,
            'report_name' => $this->report->name,
            'shared_by' => $this->sharedBy->name,
            'shared_by_id' => $this->sharedBy->id,
            'url' => $this->getReportUrl(),
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('data-lens::notifications.report_shared.subject', [
                'report_name' => $this->report->name,
            ]))
            ->greeting(__('data-lens::notifications.report_shared.greeting', [
                'name' => $notifiable->name,
            ]))
            ->line(__('data-lens::notifications.report_shared.line1', [
                'shared_by' => $this->sharedBy->name,
                'report_name' => $this->report->name,
            ]))
            ->action(
                __('data-lens::notifications.report_shared.action'),
                $this->getReportUrl()
            )
            ->line(__('data-lens::notifications.report_shared.line2'));
    }

    private function getReportUrl(): string
    {
        $parameters = ['record' => $this->report];

        $tenant = $this->resolveTenant();
        if ($tenant instanceof Model) {
            $parameters['tenant'] = $tenant;
        }

        return CustomReportResource::getUrl('view', $parameters);
    }

    private function resolveTenant(): ?Model
    {
        // When data-lens tenant_aware is enabled, the tenant relationship is registered
        if (Utils::isTenantEnabled() && $this->report->tenant) {
            return $this->report->tenant;
        }

        // Filament panel may have tenancy even without data-lens tenant_aware
        $tenantModel = filament()->getTenantModel();

        if (! $tenantModel) {
            return null;
        }

        $tenantKeyName = Utils::getTenantKeyName();
        $tenantId = $this->report->getAttribute($tenantKeyName);

        if (! $tenantId) {
            return null;
        }

        return $tenantModel::find($tenantId);
    }
}
