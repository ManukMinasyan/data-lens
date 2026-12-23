<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ModelService;

class TableColumnBuilder
{
    /**
     * @throws BindingResolutionException
     */
    public static function all(CustomReport | Model $customReport): array
    {
        return self::build($customReport, forDisplay: false);
    }

    /**
     * @return array<Column>
     *
     * @throws BindingResolutionException
     */
    public static function forDisplay(CustomReport | Model $customReport): array
    {
        return self::build($customReport, forDisplay: true);
    }

    /**
     * The stored columns that are built, in the order of all() and forDisplay().
     *
     * @return Collection<int, ColumnData>
     */
    public static function keptColumnData(CustomReport | Model $customReport): Collection
    {
        $dataModel = app($customReport->getAttribute('data_model'));

        return $customReport->columns->toCollection()
            ->reject(fn (ColumnData $columnData): bool => self::shouldRejectColumn($dataModel, $columnData))
            ->values();
    }

    private static function shouldRejectColumn(Model $dataModel, ColumnData $columnData): bool
    {
        if (ModelService::fieldReachesDataLensModel($dataModel, $columnData->field, $columnData->relationship)) {
            return true;
        }

        if (in_array($columnData->classification, [ColumnClassification::CALCULATED, ColumnClassification::FALLBACK], true)) {
            return false;
        }

        if (filled($columnData->relationship)) {
            if (! ModelService::isRelationshipAllowed($dataModel, $columnData->relationship)) {
                return true;
            }

            $relatedModel = ModelService::getClassFromRelationship($dataModel, $columnData->relationship);

            return $relatedModel !== null && $columnData->field !== '*' && (
                ! ModelService::isFieldAllowed($relatedModel, $columnData->field)
                || ModelService::fieldInvokesModelMethod($relatedModel, $columnData->field)
            );
        }

        return $columnData->field !== '*' && (
            ! ModelService::isFieldAllowed($dataModel, $columnData->field)
            || ModelService::fieldInvokesModelMethod($dataModel, $columnData->field)
        );
    }

    /**
     * @return array<Column>
     *
     * @throws BindingResolutionException
     */
    private static function build(CustomReport | Model $customReport, bool $forDisplay): array
    {
        $fieldColumnFactory = app(FieldColumnFactory::class);
        $configurator = app(TableColumnConfigurator::class);

        $dataModel = app($customReport->data_model);

        $columnDatas = self::keptColumnData($customReport);

        $columns = $columnDatas
            ->map(function (ColumnData $columnData) use ($fieldColumnFactory, $configurator, $dataModel, $columnDatas, $forDisplay): Column {
                $column = $fieldColumnFactory->create($columnData, $dataModel, $columnDatas);

                // Only a rendered table gets the item formatter: the export and the API read
                // the same columns and have to keep the stored value of a custom field.
                if ($forDisplay && ModelService::isCustomField($columnData->field)) {
                    $configurator->renderNonScalarItems($column);
                }

                return $column;
            })
            ->all();

        return self::deduplicateColumnNames($columns);
    }

    /**
     * @param  array<Column>  $columns
     * @return array<Column>
     */
    private static function deduplicateColumnNames(array $columns): array
    {
        $nameCounts = [];

        foreach ($columns as $column) {
            $name = $column->getName();
            $nameCounts[$name] = ($nameCounts[$name] ?? 0) + 1;
        }

        $duplicateNames = array_filter($nameCounts, fn (int $count): bool => $count > 1);

        if ($duplicateNames === []) {
            return $columns;
        }

        $nameIndexes = [];

        foreach ($columns as $column) {
            $name = $column->getName();

            if (! isset($duplicateNames[$name])) {
                continue;
            }

            $index = ($nameIndexes[$name] ?? 0) + 1;
            $nameIndexes[$name] = $index;

            $uniqueName = "{$name}__{$index}";
            $originalName = $name;

            // Filament reads state by column name, which the record doesn't have
            // once renamed. A copy under the original name resolves it exactly as
            // before: relationship lists, and resolvers that read by name.
            $original = clone $column;

            // The copy only resolves state, so lazy loading stays with the renamed
            // column: Filament flags only that one as rendering, and the copy would
            // stay null.
            $original->lazyLoadedState(false);

            $column->name($uniqueName);
            $column->getStateUsing(function (Column $column) use ($original): mixed {
                if ($column->hasTable()) {
                    $original->table($column->getTable());
                }

                return $original->record($column->getRecord())->getState();
            });

            $column->extraAttributes([
                'data-lens-original-name' => $originalName,
            ], merge: true);
        }

        return $columns;
    }
}
