<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Padmission\DataLens\Support\ExportPaths;

class NotifyExportCompleteJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        protected Model | Authenticatable $user,
        protected string $storagePath,
        protected string $format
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
        $downloadUrl = $this->createSignedDownloadUrl();
        $this->sendSuccessNotification($downloadUrl);
    }

    protected function createSignedDownloadUrl(): string
    {
        return ExportPaths::signedDownloadUrl(
            $this->storagePath,
            $this->user,
            $this->getDownloadUrlExpiry()
        );
    }

    protected function getDownloadUrlExpiry(): CarbonInterface
    {
        return now()->addDays(7);
    }

    protected function sendSuccessNotification(string $downloadUrl): void
    {
        Notification::make()
            ->title(__('data-lens::data-lens.results.export_ready'))
            ->body(__('data-lens::data-lens.results.export_ready_message', ['format' => $this->format]))
            ->success()
            ->actions([
                Action::make('download')
                    ->label(__('data-lens::data-lens.results.download'))
                    ->url($downloadUrl)
                    ->openUrlInNewTab(),
            ])
            ->sendToDatabase($this->user);
    }
}
