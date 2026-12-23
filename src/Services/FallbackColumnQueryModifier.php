<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\FallbackColumnNaming;
use Padmission\DataLens\Support\FallbackExpressionCompiler;

class FallbackColumnQueryModifier
{
    public function apply(Builder $query, CustomReport $report): Builder
    {
        $fallbackColumns = collect($report->columns ?? [])
            ->map(function (mixed $column): ?ColumnData {
                try {
                    return ColumnData::from($column);
                } catch (Exception) {
                    return null;
                }
            })
            ->filter(fn (?ColumnData $columnData): bool => $columnData instanceof ColumnData
                && $columnData->classification === ColumnClassification::FALLBACK
                && $columnData->fallback instanceof FallbackDefinition);

        if ($fallbackColumns->isEmpty()) {
            return $query;
        }

        $model = $query->getModel();

        $this->ensureBaseSelect($query, $model->getTable());

        $driver = $query->getConnection()->getDriverName();

        foreach ($fallbackColumns as $columnData) {
            $alias = FallbackColumnNaming::alias($columnData);

            try {
                $compiled = FallbackExpressionCompiler::compile(
                    $columnData->fallback,
                    $model,
                    $columnData->type,
                    $driver,
                );

                $query->selectRaw("{$compiled->sql} as {$alias}", $compiled->bindings);
            } catch (Exception $e) {
                Log::warning('DataLens: could not compile fallback column', [
                    'field' => $columnData->field,
                    'error' => $e->getMessage(),
                ]);

                $query->selectRaw("NULL as {$alias}");
            }
        }

        return $query;
    }

    /**
     * CalculatedFieldQueryModifier resets the select list outright, so this
     * modifier must run after it and must not reset it again here.
     */
    private function ensureBaseSelect(Builder $query, string $tableName): void
    {
        $existingColumns = $query->getQuery()->columns;

        if ($existingColumns === null || $existingColumns === []) {
            $query->select("{$tableName}.*");
        }
    }
}
