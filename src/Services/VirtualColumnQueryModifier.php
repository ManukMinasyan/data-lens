<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Models\CustomReport;

class VirtualColumnQueryModifier
{
    public function apply(Builder $query, CustomReport $report): Builder
    {
        $modelClass = $report->data_model;
        $definitions = ModelService::getVirtualColumnDefinitions($modelClass);

        if ($definitions === []) {
            return $query;
        }

        $virtualColumns = collect($report->columns ?? [])
            ->map(function (mixed $column): ?ColumnData {
                try {
                    return ColumnData::from($column);
                } catch (Exception) {
                    return null;
                }
            })
            ->filter(fn (?ColumnData $columnData): bool => $columnData instanceof ColumnData && ModelService::isVirtualColumn($columnData->field));

        if ($virtualColumns->isEmpty()) {
            return $query;
        }

        $tableName = (new $modelClass)->getTable();
        $this->ensureBaseSelect($query, $tableName);

        foreach ($virtualColumns as $columnData) {
            $this->addVirtualColumnToQuery($query, $columnData, $definitions, $tableName);
        }

        return $query;
    }

    private function ensureBaseSelect(Builder $query, string $tableName): void
    {
        $existingColumns = $query->getQuery()->columns;

        if ($existingColumns === null || $existingColumns === []) {
            $query->select("{$tableName}.*");
        }
    }

    private function addVirtualColumnToQuery(
        Builder $query,
        ColumnData $columnData,
        array $definitions,
        string $tableName
    ): void {
        $virtualKey = ModelService::getVirtualColumnKey($columnData->field);
        $alias = self::getAlias($virtualKey);

        if (! isset($definitions[$virtualKey])) {
            Log::warning("DataLens Virtual Column: Definition not found for '{$virtualKey}'.");

            return;
        }

        try {
            $definition = $definitions[$virtualKey];
            $sql = $definition->toSql($tableName);

            if ($sql === null || trim($sql) === '') {
                Log::warning("DataLens Virtual Column: Empty SQL expression for '{$virtualKey}'.");
                $query->addSelect(DB::raw("NULL as {$alias}"));

                return;
            }

            $query->addSelect(DB::raw("({$sql}) as {$alias}"));
        } catch (Exception $e) {
            Log::error('DataLens Virtual Column: Error processing column.', [
                'error' => $e->getMessage(),
            ]);

            $query->addSelect(DB::raw("NULL as {$alias}"));
        }
    }

    public static function getAlias(string $virtualKey): string
    {
        $alias = 'virtual_' . $virtualKey;
        $alias = substr($alias, 0, 64);
        $sanitized = preg_replace('/[^a-zA-Z0-9_]/', '_', $alias);

        if (preg_match('/^\d/', (string) $sanitized)) {
            return '_' . $sanitized;
        }

        return $sanitized;
    }
}
