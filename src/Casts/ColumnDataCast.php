<?php

declare(strict_types=1);

namespace Padmission\DataLens\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Utils;
use Spatie\LaravelData\DataCollection;

class ColumnDataCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): DataCollection
    {
        $data = json_decode((string) $value, true);

        if (is_array($data)) {
            $data = self::normalizeRows($data);
        }

        return ColumnData::collect($data, DataCollection::class)
            ->filter(fn (ColumnData $column): bool => $this->shouldIncludeColumn($column));
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, mixed>
     */
    public static function normalizeRows(array $rows): array
    {
        $cast = new self;

        return array_map($cast->normalizeRow(...), $rows);
    }

    private function normalizeRow(array $columnData): array
    {
        if (($columnData['classification'] ?? null) === ColumnClassification::CALCULATED->value
            && empty($columnData['field'])) {
            $columnData['field'] = $this->generateDeterministicFieldName($columnData);
        }

        if (($columnData['classification'] ?? null) === ColumnClassification::FALLBACK->value) {
            if (empty($columnData['field'])) {
                $columnData['field'] = $this->generateDeterministicFallbackFieldName($columnData);
            }

            $columnData = $this->filterUnavailableFallbackSources($columnData);
        }

        // `fallback` is a hidden input on every column row, so a simple or
        // aggregate column stores it as `[]`. FallbackDefinition has no
        // default for `sources`, so an empty array cannot hydrate and throws
        // for the whole report. Normalising on read also repairs rows that
        // were already written that way.
        if (empty($columnData['fallback'])) {
            $columnData['fallback'] = null;
        }

        return $columnData;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if ($value instanceof DataCollection) {
            $value = $value->toArray();
        }

        return json_encode($value);
    }

    protected function shouldIncludeColumn(ColumnData $column): bool
    {
        if ($this->isDisabledAggregateColumn($column)) {
            return false;
        }

        return ! $this->isDisabledCustomFieldColumn($column);
    }

    private function isDisabledAggregateColumn(ColumnData $column): bool
    {
        return $this->isAggregateColumn($column) && ! Utils::isAggregateColumnsEnabled();
    }

    private function isDisabledCustomFieldColumn(ColumnData $column): bool
    {
        return $this->isCustomFieldColumn($column) && ! Utils::integrationCustomFieldsEnabled();
    }

    private function isCustomFieldColumn(ColumnData $column): bool
    {
        return ModelService::isCustomField($column->field);
    }

    protected function isAggregateColumn(ColumnData $column): bool
    {
        if ($this->hasAggregateClassification($column)) {
            return true;
        }

        return $this->hasAggregateFunction($column);
    }

    private function hasAggregateClassification(ColumnData $column): bool
    {
        return $column->classification === ColumnClassification::AGGREGATE;
    }

    private function hasAggregateFunction(ColumnData $column): bool
    {
        return $column->aggregateFunction instanceof AggregateFunction;
    }

    private function generateDeterministicFallbackFieldName(array $columnData): string
    {
        $sources = $columnData['fallback']['sources'] ?? [];

        return 'fb_' . substr(md5(json_encode($sources)), 0, 12);
    }

    /**
     * A fallback column is not itself a custom field, so it survives when the
     * integration is off — but any custom-field source inside it cannot be
     * resolved and is dropped, leaving the rest of the chain intact.
     */
    private function filterUnavailableFallbackSources(array $columnData): array
    {
        if (Utils::integrationCustomFieldsEnabled()) {
            return $columnData;
        }

        $sources = $columnData['fallback']['sources'] ?? [];

        if ($sources === []) {
            return $columnData;
        }

        $columnData['fallback']['sources'] = array_values(array_filter(
            $sources,
            fn (array $source): bool => ! ModelService::isCustomField((string) ($source['field'] ?? '')),
        ));

        return $columnData;
    }

    private function generateDeterministicFieldName(array $columnData): string
    {
        $expression = $columnData['calculated_expression'] ?? [];

        $hashSource = implode('|', [
            $expression['leftOperand'] ?? '',
            $expression['operation'] ?? '',
            $expression['rightOperand'] ?? '',
            $expression['leftOperandType'] ?? '',
            $expression['rightOperandType'] ?? '',
            $expression['dateUnit'] ?? '',
        ]);

        $hash = substr(md5($hashSource), 0, 12);

        return 'calc_' . $hash;
    }
}
