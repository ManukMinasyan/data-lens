<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Illuminate\Support\Str;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumnConfiguration;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ModelService;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ColumnData extends Data
{
    public function __construct(
        public string $field,
        public string $label,
        #[WithCast(EnumCast::class)]
        public ColumnType $type,
        #[WithCast(EnumCast::class)]
        public ?AggregateFunction $aggregateFunction = null,
        public ?string $relationship = null,
        public ?ColumnSettingsData $settings = null,
        public ?array $aggregateFilters = null,
        public ?ColumnAliasData $alias = null,
        #[WithCast(EnumCast::class)]
        public ?ColumnClassification $classification = null,
        public ?array $format = null,
        public ?CalculatedFieldExpression $calculatedExpression = null,
        public ?FallbackDefinition $fallback = null,
    ) {}

    public function getFullName(): string
    {
        if ($this->aggregateFunction instanceof AggregateFunction) {
            return $this->isCustomField() && $this->relationship
                ? $this->formatCustomFieldAggregateName()
                : $this->formatAggregateName();
        }

        if (! in_array($this->relationship, [null, '', '0'], true)) {
            return "{$this->relationship}.{$this->field}";
        }

        return $this->field;
    }

    private function formatAggregateName(): string
    {
        if (in_array($this->relationship, [null, '', '0'], true)) {
            return $this->field;
        }

        $pattern = AggregateColumnConfiguration::COLUMN_NAME_FORMATS[$this->aggregateFunction->value] ??
            '{relationship}_{function}_{field}';

        return strtr($pattern, [
            '{relationship}' => Str::snake($this->relationship),
            '{function}' => Str::snake($this->aggregateFunction->value),
            '{field}' => $this->field,
        ]);
    }

    private function isCustomField(): bool
    {
        return ModelService::isCustomField($this->field);
    }

    private function formatCustomFieldAggregateName(): string
    {
        // Normalize field name to handle both '::' and '__' formats for backward compatibility
        $normalizedField = ModelService::normalizeCustomFieldName($this->field);
        $customFieldCode = str($normalizedField)->after('custom_fields::')->toString();
        $functionValue = strtolower($this->aggregateFunction->value);

        if ($this->aggregateFunction->value === 'COUNT') {
            return "{$this->relationship}_custom_field_{$customFieldCode}_count";
        }

        return "{$this->relationship}_custom_field_{$customFieldCode}_{$functionValue}_value";
    }
}
