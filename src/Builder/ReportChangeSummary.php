<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Padmission\DataLens\Data\ColumnData;

final readonly class ReportChangeSummary
{
    public function __construct(private ReportDefinitionText $text) {}

    /**
     * @return array<int, string>
     */
    public function lines(?ReportDefinition $before, ReportDefinition $after, string $globalLogic = 'or'): array
    {
        return [
            ...$this->modelLines($before, $after),
            ...$this->columnLines($before, $after),
            ...$this->filterLines($before, $after, $globalLogic),
            ...$this->summaryLines($before, $after),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function modelLines(?ReportDefinition $before, ReportDefinition $after): array
    {
        if (! $before instanceof ReportDefinition || $before->dataModel === $after->dataModel) {
            return [];
        }

        return [$this->line('changed_model', ['model' => $this->text->modelLabel($after->dataModel)])];
    }

    /**
     * @return array<int, string>
     */
    private function columnLines(?ReportDefinition $before, ReportDefinition $after): array
    {
        $previous = array_values($before->columns ?? []);
        $next = array_values($after->columns);
        $pairs = $this->pairColumns($previous, $next);
        $lines = [];

        foreach ($previous as $index => $column) {
            if (! in_array($index, $pairs, true)) {
                $lines[] = $this->line('removed_column', ['label' => $this->labelOf($column)]);
            }
        }

        foreach ($next as $index => $column) {
            if (! array_key_exists($index, $pairs)) {
                $lines[] = $this->line('added_column', ['label' => $this->labelOf($column)]);

                continue;
            }

            $old = $previous[$pairs[$index]];

            if ($this->labelOf($old) !== $this->labelOf($column)) {
                $lines[] = $this->line('renamed_column', [
                    'from' => $this->labelOf($old),
                    'to' => $this->labelOf($column),
                ]);
            }

            if ($this->settingsOf($old) != $this->settingsOf($column)) {
                $lines[] = $this->line('changed_column', ['label' => $this->labelOf($column)]);
            }
        }

        $matchedOrder = array_values($pairs);

        if ($matchedOrder !== $this->sorted($matchedOrder)) {
            $lines[] = $this->line('reordered_columns');
        }

        return $lines;
    }

    /**
     * Pairs each new column with the old column it continues. Columns on the same field pair
     * by label first, then by position, so one of two repeated columns can be renamed.
     *
     * @param  list<ColumnData>  $previous
     * @param  list<ColumnData>  $next
     * @return array<int, int> new index => old index, in new order
     */
    private function pairColumns(array $previous, array $next): array
    {
        $unpaired = [];

        foreach ($previous as $index => $column) {
            $unpaired[$column->getFullName()][$index] = $column;
        }

        $pairs = [];

        foreach ($next as $index => $column) {
            $name = $column->getFullName();

            foreach ($unpaired[$name] ?? [] as $oldIndex => $old) {
                if ($this->labelOf($old) === $this->labelOf($column)) {
                    $pairs[$index] = $oldIndex;
                    unset($unpaired[$name][$oldIndex]);

                    break;
                }
            }
        }

        foreach ($next as $index => $column) {
            $name = $column->getFullName();

            if (! array_key_exists($index, $pairs) && ($unpaired[$name] ?? []) !== []) {
                $pairs[$index] = array_key_first($unpaired[$name]);
                unset($unpaired[$name][$pairs[$index]]);
            }
        }

        ksort($pairs);

        return $pairs;
    }

    /**
     * @param  list<int>  $values
     * @return list<int>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @return array<int, string>
     */
    private function filterLines(?ReportDefinition $before, ReportDefinition $after, string $globalLogic): array
    {
        $previous = $before?->canonicalFilterGroups() ?? [];
        $next = $after->canonicalFilterGroups();

        if ($previous === $next) {
            return [];
        }

        $text = $this->text->filters($after->dataModel, $after->filterGroups, $globalLogic);

        return $text === ''
            ? [$this->line('filters_removed')]
            : [$this->line('filtered', ['filters' => $text])];
    }

    /**
     * @return array<int, string>
     */
    private function summaryLines(?ReportDefinition $before, ReportDefinition $after): array
    {
        $previous = collect($before->summaries ?? [])->filter(fn (SummaryDefinition $summary): bool => $summary->id !== null)->keyBy('id');
        $kept = [];
        $lines = [];

        foreach ($after->summaries as $summary) {
            $existing = $summary->id === null ? null : $previous->get($summary->id);

            if (! $existing instanceof SummaryDefinition) {
                $lines[] = $this->line('added_summary', ['name' => $summary->name]);

                continue;
            }

            $kept[] = $existing->id;

            if ($existing->name !== $summary->name || $existing->configuration != $summary->configuration) {
                $lines[] = $this->line('changed_summary', ['name' => $summary->name]);
            }
        }

        foreach ($previous as $id => $summary) {
            if (! in_array($id, $kept, true)) {
                $lines[] = $this->line('removed_summary', ['name' => $summary->name]);
            }
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsOf(ColumnData $column): array
    {
        $values = json_decode($column->toJson(), true, flags: JSON_THROW_ON_ERROR);
        unset($values['label']);

        return $values;
    }

    private function labelOf(ColumnData $column): string
    {
        return filled($column->label) ? $column->label : str($column->field)->afterLast('::')->headline()->toString();
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function line(string $key, array $replace = []): string
    {
        return __("data-lens::data-lens.builder.changes.{$key}", $replace);
    }
}
