<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class SummaryDefinition extends Data
{
    /**
     * @param  array<string, mixed>  $configuration
     */
    public function __construct(
        public ?int $id,
        public string $name,
        public array $configuration,
    ) {}

    /**
     * Every field the summary groups by or totals, read the same way for validation, the
     * dependency check on Save changes and the definition text.
     *
     * @return list<array{field: string, relationship: ?string, grouping: bool, function: ?string}>
     */
    public function fieldPaths(): array
    {
        $paths = [];

        foreach ($this->configuration['grouping']['columns'] ?? [] as $column) {
            $field = is_array($column) ? ($column['field_name'] ?? null) : $column;
            $relationship = is_array($column) ? ($column['relationship'] ?? null) : null;

            $paths[] = [
                'field' => is_string($field) ? $field : '',
                'relationship' => is_string($relationship) && $relationship !== '' ? $relationship : null,
                'grouping' => true,
                'function' => null,
            ];
        }

        foreach ($this->configuration['aggregations'] ?? [] as $aggregation) {
            $field = is_array($aggregation) ? ($aggregation['source_column'] ?? null) : null;
            $function = is_array($aggregation) ? ($aggregation['function'] ?? null) : null;

            $paths[] = [
                'field' => is_scalar($field) ? (string) $field : '',
                'relationship' => null,
                'grouping' => false,
                'function' => is_string($function) ? $function : null,
            ];
        }

        return $paths;
    }

    /**
     * The key the field has among a report's summary field options.
     */
    public static function optionKey(string $field): string
    {
        return str_replace('custom_fields__', 'custom_fields::', $field);
    }
}
