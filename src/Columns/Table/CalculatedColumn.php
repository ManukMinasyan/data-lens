<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column as BaseColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnAliasData;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exceptions\CalculatedColumnException;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Support\CompiledExpression;
use Padmission\DataLens\Support\FallbackColumnNaming;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Support\SafeDateFormatter;

class CalculatedColumn implements ColumnInterface
{
    public function __construct(
        private readonly ColumnFormattingService $columnFormattingService
    ) {}

    public function make(Model $dataModel, ColumnData $columnData): BaseColumn
    {
        $this->validateColumnData($columnData);

        $columnName = $this->formatColumnName($columnData);

        $column = $this->createColumnByType($columnName, $columnData);

        $column->searchable(false)
            ->sortable(query: fn (Builder $query, string $direction): Builder => $this->applySorting($query, $columnName, $direction))
            ->label($columnData->label);

        if ($columnData->format !== null && $columnData->format !== []) {
            $this->configureFormatting($column, $columnData);
        }

        return $column;
    }

    public function applyToQuery(Builder $query, ColumnData $columnData, array $availableColumns): void
    {
        if (! $columnData->calculatedExpression instanceof CalculatedFieldExpression) {
            return;
        }

        $columnName = $this->formatColumnName($columnData);
        $compiled = $this->buildCompiledExpression(
            $query->getModel(),
            $columnData->calculatedExpression,
            $availableColumns,
            $query->getConnection()->getDriverName(),
            $query->getConnection()->getName(),
        );

        $query->selectRaw("{$compiled->sql} as {$columnName}", $compiled->bindings);
    }

    private function createColumnByType(string $columnName, ColumnData $columnData): TextColumn | IconColumn
    {
        // Create base column - formatting will be applied later via configureFormatting()
        // We only apply default type-specific formatting if there are NO custom format settings
        $hasFormatSettings = $columnData->format !== null && $columnData->format !== [];

        return match ($columnData->type) {
            ColumnType::BOOLEAN => IconColumn::make($columnName)->boolean(),
            ColumnType::BADGE => TextColumn::make($columnName)->badge(),
            ColumnType::MONEY => $this->createMoneyColumn($columnName, $columnData, $hasFormatSettings),
            ColumnType::DATE => $this->createDateColumn($columnName, $columnData, $hasFormatSettings, 'date'),
            ColumnType::DATE_TIME => $this->createDateColumn($columnName, $columnData, $hasFormatSettings, 'datetime'),
            default => TextColumn::make($columnName),
        };
    }

    private function createMoneyColumn(string $columnName, ColumnData $columnData, bool $hasFormatSettings): TextColumn
    {
        $column = TextColumn::make($columnName);

        // Only apply default money formatting if no custom format settings will override it
        if (! $hasFormatSettings || empty($columnData->format['currency'] ?? null)) {
            $column->money();
        }

        return $column;
    }

    private function createDateColumn(string $columnName, ColumnData $columnData, bool $hasFormatSettings, string $defaultFormat): TextColumn
    {
        $column = TextColumn::make($columnName);

        // Only apply default date formatting if no custom format settings will override it
        if (! $hasFormatSettings || (empty($columnData->format['date_format'] ?? null) && empty($columnData->format['date_format_custom'] ?? null))) {
            SafeDateFormatter::apply(
                $column,
                $defaultFormat === 'date' ? ColumnType::DATE : ColumnType::DATE_TIME,
            );
        }

        return $column;
    }

    private function validateColumnData(ColumnData $columnData): void
    {
        if (! $columnData->calculatedExpression instanceof CalculatedFieldExpression) {
            throw CalculatedColumnException::missingExpression($columnData->field);
        }
    }

    private function formatColumnName(ColumnData $columnData): string
    {
        if ($columnData->alias instanceof ColumnAliasData && $columnData->alias->alias !== null) {
            return FallbackColumnNaming::sanitize(Str::snake($columnData->alias->alias));
        }

        return FallbackColumnNaming::sanitize('calculated_' . Str::snake($columnData->field));
    }

    private function buildCompiledExpression(
        Model $baseModel,
        CalculatedFieldExpression $expression,
        array $availableColumns,
        ?string $driver = null,
        ?string $connectionName = null,
    ): CompiledExpression {
        $columnMappings = [];
        $mappingBindings = [];

        foreach ($availableColumns as $column) {
            if (! $column instanceof ColumnData) {
                continue;
            }

            $reference = $this->getColumnSqlReference($baseModel, $column, $connectionName);
            if ($reference instanceof CompiledExpression) {
                $columnMappings[$column->field] = $reference->sql;
                $mappingBindings[$column->field] = $reference->bindings;
            }
        }

        foreach ([[$expression->isLeftOperandConstant(), $expression->leftOperand], [$expression->isRightOperandConstant(), $expression->rightOperand]] as [$isConstant, $operand]) {
            if (! $isConstant && ! array_key_exists($operand, $columnMappings) && ! ModelService::isFieldAllowed($baseModel, $operand)) {
                return CompiledExpression::null();
            }
        }

        return $expression->toCompiledExpression($columnMappings, $mappingBindings, $driver);
    }

    private function getColumnSqlReference(Model $baseModel, ColumnData $column, ?string $connectionName = null): ?CompiledExpression
    {
        if (! in_array($column->relationship, [null, '', '0'], true)) {
            return RelationColumnExpressionCompiler::compile($baseModel, $column->relationship, $column->field)
                ?? CompiledExpression::null();
        }

        if (! ModelService::isFieldAllowed($baseModel, $column->field)) {
            return null;
        }

        return new CompiledExpression(SafeIdentifierEscaper::buildColumnReference($column->field, $baseModel->getTable(), $connectionName));
    }

    private function configureFormatting(TextColumn | IconColumn $column, ColumnData $columnData): void
    {
        if ($columnData->format !== null && $columnData->format !== []) {
            $this->columnFormattingService->applyFormatSettings($column, $columnData->format, $columnData->type);
        }
    }

    private function applySorting(Builder $query, string $columnName, string $direction): Builder
    {
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return $query->orderBy($columnName, $direction);
    }
}
