<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class NotifyExportFailedJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        protected Model | Authenticatable $user
    ) {
        $this->configureQueue();
    }

    protected function configureQueue(): void
    {
        $queue = config('data-lens.exports.queue');
        if (! in_array($queue, [null, '', '0'], true)) {
            $this->onQueue($queue);
        }
    }

    public function handle(): void
    {
        Notification::make()
            ->title(__('data-lens::data-lens.results.export_failed'))
            ->body(__('data-lens::data-lens.results.export_failed_message'))
            ->danger()
            ->sendToDatabase($this->user);
    }
}
