<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use RuntimeException;

class SummaryDependencyBroken extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $missingFields
     * @param  array<string, string>  $labels
     */
    public function __construct(public readonly array $missingFields, array $labels = [])
    {
        $fields = collect($missingFields)
            ->flatten()
            ->map(fn (string $field): string => $labels[$field] ?? str($field)->afterLast('::')->afterLast('.')->headline()->toString())
            ->unique()
            ->implode(', ');

        parent::__construct(__('data-lens::data-lens.builder.errors.summary_dependency', [
            'summaries' => implode(', ', array_keys($missingFields)),
            'fields' => $fields,
        ]));
    }
}
