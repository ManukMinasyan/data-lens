<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table\Aggregate;

use Filament\Tables\Columns\Column as BaseColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Padmission\DataLens\Columns\Table\ColumnInterface;
use Padmission\DataLens\Data\ColumnAliasData;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Exceptions\AggregateColumnException;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\AggregateColumnNaming;

/**
 * Creates aggregate columns with optimized database querying
 */
class AggregateColumn implements ColumnInterface
{
    public function __construct(
        private readonly StandardFieldProcessor $standardFieldProcessor,
        private readonly CustomFieldProcessor $customFieldProcessor
    ) {}

    /**
     * Create an aggregate column based on column data
     *
     * This implementation drastically reduces database queries by:
     * 1. Using batch loading for all records visible in the table
     * 2. Caching relationship metadata to prevent redundant lookups
     * 3. Optimizing query patterns to eliminate N+1 problems
     *
     * @throws AggregateColumnException When required data is missing
     */
    public function make(Model $dataModel, ColumnData $columnData, ?Collection $reportColumns = null): BaseColumn
    {
        $this->validateColumnData($columnData);

        $reportColumns ??= collect([$columnData]);
        $columnName = AggregateColumnNaming::alias($columnData, $reportColumns);

        $column = TextColumn::make($columnName)
            ->searchable(false)
            ->label($columnData->label);

        $this->applyAliasConfiguration($column, $columnData);

        if (ModelService::isCustomField($columnData->field)) {
            $this->customFieldProcessor->configureCustomFieldColumn($column, $dataModel, $columnData, $reportColumns);
        } else {
            $this->standardFieldProcessor->configureStandardColumn($column, $dataModel, $columnData, $reportColumns);
        }

        return $column;
    }

    /**
     * Validate column data for aggregate columns
     *
     * @throws AggregateColumnException When validation fails
     */
    private function validateColumnData(ColumnData $columnData): void
    {
        if (in_array($columnData->relationship, [null, '', '0'], true)) {
            throw AggregateColumnException::missingRelationship($columnData->field);
        }

        if (! $columnData->aggregateFunction instanceof AggregateFunction) {
            throw AggregateColumnException::missingAggregateFunction($columnData->field);
        }
    }

    private function applyAliasConfiguration(BaseColumn $column, ColumnData $columnData): void
    {
        if (! $columnData->alias instanceof ColumnAliasData) {
            return;
        }

        if (! in_array($columnData->alias->alias, [null, '', '0'], true)) {
            $column->extraAttributes([
                'data-lens-alias' => $columnData->alias->alias,
                'data-lens-use-alias-for-exports' => $columnData->alias->use_for_exports ? 'true' : 'false',
                'data-lens-use-alias-for-schedules' => $columnData->alias->use_for_schedules ? 'true' : 'false',
            ], merge: true);
        }
    }
}
