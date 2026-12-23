<?php

declare(strict_types=1);

namespace Padmission\DataLens\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Padmission\DataLens\Models\CustomReport;

class ReportSharedWithTenantNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly CustomReport $report) {}

    public function via(object $notifiable): array
    {
        $channels = [];

        if ((bool) config('data-lens.features.sharing.notifications.tenant_database', true)) {
            $channels[] = 'database';
        }

        if ((bool) config('data-lens.features.sharing.notifications.tenant_email', false)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('data-lens::data-lens.notifications.tenant_shared.subject', ['report' => $this->report->name]))
            ->line(__('data-lens::data-lens.notifications.tenant_shared.body', ['report' => $this->report->name]));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'report_id' => $this->report->id,
            'report_name' => $this->report->name,
        ];
    }
}
