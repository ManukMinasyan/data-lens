<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\DataLens;

class ReportCacheInvalidation
{
    public function invalidateModelClass(string $modelClass, int | string | null $tenantId = null): void
    {
        $reportIds = $this->reportIdsQuery($modelClass, $tenantId)->pluck('id')->all();

        if ($reportIds === []) {
            return;
        }

        $summaryModel = DataLens::customReportSummaryModel();

        $summaryIds = $summaryModel::withoutGlobalScopes()
            ->whereIn('custom_report_id', $reportIds)
            ->pluck('id')
            ->all();

        // Reset first, so a failing cache store can't leave these populated. Not gated on
        // CacheManager::isEnabled(): these columns are a database-level cache that
        // SummaryDataService reads whether or not the cache store is on, so leaving them
        // populated serves stale summaries.
        if ($summaryIds !== []) {
            $summaryModel::withoutGlobalScopes()
                ->whereIn('id', $summaryIds)
                ->where(fn ($query) => $query->whereNotNull('cached_at')->orWhereNotNull('cached_data'))
                ->update([
                    'cached_data' => null,
                    'cached_at' => null,
                ]);
        }

        CacheManager::clearReportCaches($reportIds, $summaryIds);
    }

    protected function reportIdsQuery(string $modelClass, int | string | null $tenantId): Builder
    {
        $reportModel = DataLens::customReportModel();

        return $reportModel::withoutGlobalScopes()->where('data_model', $modelClass);
    }
}
