<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Padmission\DataLens\Events\CustomReportUserAttached;

class CustomReportUser extends Pivot
{
    protected static function boot(): void
    {
        parent::boot();

        // Fire event when users are attached (for notifications)
        static::created(function (CustomReportUser $pivot): void {
            // Only dispatch event if notifications are enabled
            $databaseEnabled = config('data-lens.features.sharing.notifications.database', true);
            $emailEnabled = config('data-lens.features.sharing.notifications.email', true);

            if (! $databaseEnabled && ! $emailEnabled) {
                return;
            }

            // Get the report and dispatch event
            $report = $pivot->customReport;

            if ($report && auth()->check()) {
                CustomReportUserAttached::dispatch(
                    $report,
                    [$pivot->user_id],
                    auth()->user()
                );
            }
        });
    }

    public function customReport()
    {
        return $this->belongsTo(
            config('data-lens.models.custom_report', CustomReport::class),
            'custom_report_id'
        );
    }
}
