<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Illuminate\Support\Arr;
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Filters\Builder\FilterSentence;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\ModelLabelResolver;
use Throwable;

final class ReportDefinitionText
{
    /**
     * @param  array<string, string>  $summaryFieldLabels
     */
    public function forReport(ReportDefinition $definition, string $globalLogic, array $summaryFieldLabels): string
    {
        $text = $this->modelLabel($definition->dataModel);

        $filters = $this->filters($definition->dataModel, $definition->filterGroups, $globalLogic);

        if ($filters !== '') {
            $text .= __('data-lens::data-lens.builder.definition.filtered_to', ['filters' => $filters]);
        }

        $fields = $this->groupingLabels($definition, $summaryFieldLabels);

        if ($fields !== []) {
            $text .= __('data-lens::data-lens.builder.definition.grouped_by', ['fields' => $this->join($fields)]);
        }

        return $text;
    }

    /**
     * @param  array<int, FilterGroupData|array<string, mixed>>  $filterGroups
     */
    public function filters(string $model, array $filterGroups, string $globalLogic): string
    {
        $groups = [];

        foreach ($filterGroups as $group) {
            $group = $group instanceof FilterGroupData
                ? json_decode($group->toJson(), true, flags: JSON_THROW_ON_ERROR)
                : $group;

            $sentences = array_map(
                fn (array $expression): string => FilterSentence::plainForExpression($expression, $model),
                array_values(array_filter($group['data']['expressions'] ?? [], is_array(...))),
            );

            if ($sentences !== []) {
                $groups[] = ['logic' => $group['data']['logic_operator'] ?? 'and', 'sentences' => $sentences];
            }
        }

        $wrap = count($groups) > 1;

        $texts = array_map(function (array $group) use ($wrap): string {
            $text = implode(' ' . $this->word($group['logic']) . ' ', $group['sentences']);

            return $wrap && count($group['sentences']) > 1 ? "({$text})" : $text;
        }, $groups);

        return implode(' ' . $this->word($globalLogic) . ' ', $texts);
    }

    /**
     * @param  array<string, string>  $summaryFieldLabels
     * @return array<int, string>
     */
    private function groupingLabels(ReportDefinition $definition, array $summaryFieldLabels): array
    {
        $labels = [];

        foreach ($definition->summaries as $summary) {
            foreach ($summary->fieldPaths() as $path) {
                if ($path['grouping'] && $path['field'] !== '') {
                    $labels[] = $this->groupingLabel($definition->dataModel, $path['field'], $summaryFieldLabels);
                }
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * @param  array<string, string>  $summaryFieldLabels
     */
    private function groupingLabel(string $model, string $name, array $summaryFieldLabels): string
    {
        $name = ModelService::normalizeCustomFieldName((string) preg_replace('/__\d+$/', '', $name));

        if (isset($summaryFieldLabels[$name])) {
            return $summaryFieldLabels[$name];
        }

        $position = strrpos($name, '.');
        $relationship = $position === false ? '' : substr($name, 0, $position);
        $field = $position === false ? $name : substr($name, $position + 1);

        try {
            $target = $relationship === '' ? $model : ModelService::getClassFromRelationship($model, $relationship);

            return ModelService::getModelFields((string) $target)[$field] ?? ModelService::createLabelFromColumn($field);
        } catch (Throwable) {
            return ModelService::createLabelFromColumn($field);
        }
    }

    /**
     * @param  array<int, string>  $items
     */
    private function join(array $items): string
    {
        return Arr::join($items, ', ', ' ' . __('data-lens::data-lens.builder.definition.and') . ' ');
    }

    public function modelLabel(string $model): string
    {
        return (string) preg_replace('/ \([^)]*\\\\[^)]*\)$/', '', ModelLabelResolver::plural($model));
    }

    private function word(string $logic): string
    {
        return __('data-lens::data-lens.builder.definition.' . ($logic === 'or' ? 'or' : 'and'));
    }
}
