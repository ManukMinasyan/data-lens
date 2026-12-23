<?php

declare(strict_types=1);

namespace Padmission\DataLens\Listeners;

use BadMethodCallException;
use Illuminate\Support\Facades\Notification;
use Padmission\DataLens\Events\CustomReportUserAttached;
use Padmission\DataLens\Notifications\ReportSharedNotification;

class SendReportSharedNotifications
{
    public function handle(CustomReportUserAttached $event): void
    {
        if (! $this->shouldSendNotifications()) {
            return;
        }

        $notificationClass = config(
            'data-lens.features.sharing.notifications.notification_class',
            ReportSharedNotification::class
        );

        $userModel = config('data-lens.user_model');
        $users = $userModel::whereIn('id', $event->userIds)->get();

        try {
            Notification::send(
                $users,
                new $notificationClass($event->report, $event->attachedBy)
            );
        } catch (BadMethodCallException $e) {
            // User model may not implement Notifiable trait (e.g., in test environment)
            // Silently fail in this case
            if (! str_contains($e->getMessage(), 'routeNotificationFor')) {
                throw $e;
            }
        }
    }

    protected function shouldSendNotifications(): bool
    {
        $databaseEnabled = config('data-lens.features.sharing.notifications.database', true);
        $emailEnabled = config('data-lens.features.sharing.notifications.email', true);

        return $databaseEnabled || $emailEnabled;
    }
}
