<?php

declare(strict_types=1);

namespace Padmission\DataLens\Observers;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CacheInvalidator;

class CacheInvalidationObserver
{
    /**
     * Handle model updates to invalidate related report caches
     */
    public function updated(Model $model): void
    {
        $this->invalidateRelatedReportCaches($model);
    }

    /**
     * Handle model creation to invalidate related report caches
     */
    public function created(Model $model): void
    {
        $this->invalidateRelatedReportCaches($model);
    }

    /**
     * Handle model deletion to invalidate related report caches
     */
    public function deleted(Model $model): void
    {
        $this->invalidateRelatedReportCaches($model);
    }

    /**
     * Find and invalidate caches for all reports that use this model
     */
    private function invalidateRelatedReportCaches(Model $model): void
    {
        app(CacheInvalidator::class)->invalidateFor($model);
    }

    /**
     * Listen for writes to every model that has a report. This runs on every request the host app
     * serves, so it must not query: the models with reports are looked up at the first write.
     */
    public static function registerForDataLensModels(): void
    {
        $reportedModels = null;

        // The list may have been read inside the transaction that is now undone
        Event::listen(TransactionRolledBack::class, static function () use (&$reportedModels): void {
            $reportedModels = null;
        });

        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: *", static function (string $name, array $payload) use ($event, &$reportedModels): void {
                $model = $payload[0];
                $reportedModels ??= self::reportedModels();

                if (isset($reportedModels[$model::class])) {
                    app(static::class)->{$event}($model);
                }
            });
        }
    }

    /**
     * @return array<string, int>
     */
    private static function reportedModels(): array
    {
        try {
            // A query against a missing table would abort the write's own transaction on PostgreSQL
            if (! Schema::hasTable(config('data-lens.table_names.custom_reports', 'custom_reports'))) {
                return [];
            }

            // The answer is kept for the whole process, so a scope active at the first write must not narrow it
            return CustomReport::withoutGlobalScopes()->distinct('data_model')->pluck('data_model')->flip()->all();
        } catch (Exception $e) {
            if (config('app.debug')) {
                logger()->warning('Data Lens cache invalidation could not list the models with reports: ' . $e->getMessage());
            }

            return [];
        }
    }
}
