<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use Padmission\DataLens\Filters\Table\Strategies\Aggregate\AggregateExpressionBuilder;
use Padmission\DataLens\Services\FilterTypeResolver;

/**
 * Finds conditions that can't run as written (missing field, operator or
 * value, reversed ranges) and fingerprints conditions so the builder can tell
 * which ones the person changed.
 *
 * Only changed or new conditions block saving. A condition that was already
 * stored that way is flagged but never stops a report from saving, so
 * opening and re-saving an older report always works.
 */
final class FilterIssues
{
    /**
     * @return array<string, string> Outline path => message
     */
    public static function collect(FilterTree $tree, ?string $model): array
    {
        $issues = [];

        foreach ($tree->groups as $i => $group) {
            foreach ($tree->expressions($i) as $j => $expression) {
                $path = "g{$i}.e{$j}";
                $message = self::forExpression($expression, $model);

                if ($message !== null) {
                    $issues[$path] = $message;
                }

                if (($expression['type'] ?? null) === 'relationship_expression') {
                    $relatedModel = FilterSentence::relatedModel($expression['data'] ?? [], $model);

                    foreach (array_values($expression['data']['fields'] ?? []) as $k => $condition) {
                        $conditionMessage = is_array($condition) ? self::forField($condition['data'] ?? [], $relatedModel) : null;

                        if ($conditionMessage !== null) {
                            $issues["{$path}.f{$k}"] = $conditionMessage;
                        }
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $expression
     */
    public static function forExpression(array $expression, ?string $model): ?string
    {
        $data = is_array($expression['data'] ?? null) ? $expression['data'] : [];

        return match ($expression['type'] ?? null) {
            'field_expression' => self::forField($data, $model),
            'relationship_expression' => FilterSentence::relationshipSegments($data) === []
                ? __('data-lens::data-lens.filter_builder.issues.choose_relationship')
                : null,
            'aggregate_expression' => self::forAggregate($data),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function forField(array $data, ?string $model): ?string
    {
        if (blank($data['field'] ?? null)) {
            return __('data-lens::data-lens.filter_builder.issues.choose_field');
        }

        $operator = $data['operator'] ?? null;

        if (blank($operator)) {
            return __('data-lens::data-lens.filter_builder.issues.choose_condition');
        }

        if (! FilterTypeResolver::conditionRequiresValue((string) $operator)) {
            return null;
        }

        $source = $data['value_source'] ?? null;

        if ($source === 'field') {
            return blank($data['value_field'] ?? null) ? __('data-lens::data-lens.filter_builder.issues.choose_compare_field') : null;
        }

        if ($source === 'dynamic') {
            return blank($data['value_dynamic'] ?? null) ? __('data-lens::data-lens.filter_builder.issues.choose_dynamic') : null;
        }

        $type = FieldCatalog::type((string) $data['field'], $model);

        switch (ConditionEditor::shape((string) $operator)) {
            case 'range':
                $start = FilterSentence::effectiveValue($data, 'value_start');
                $end = FilterSentence::effectiveValue($data, 'value_end');

                if (self::isBlank($start) || self::isBlank($end)) {
                    return __('data-lens::data-lens.filter_builder.issues.needs_both');
                }

                if (is_numeric($start) && is_numeric($end) && (float) $start > (float) $end) {
                    return __('data-lens::data-lens.filter_builder.issues.range_order');
                }

                if ($type === 'date' && ! is_numeric($start) && ! is_numeric($end) && strtotime((string) $start) !== false && strtotime((string) $end) !== false && strtotime((string) $start) > strtotime((string) $end)) {
                    return __('data-lens::data-lens.filter_builder.issues.date_range_order');
                }

                return null;

            case 'relative':
                $amount = $data['value'] ?? null;

                if (self::isBlank($amount)) {
                    return __('data-lens::data-lens.filter_builder.issues.needs_amount');
                }

                if (! is_numeric($amount) || (float) $amount < 1 || floor((float) $amount) !== (float) $amount) {
                    return __('data-lens::data-lens.filter_builder.issues.whole_number');
                }

                return null;

            case 'list':
                $list = $data['value_array'] ?? null;
                $value = $data['value'] ?? null;
                $hasList = (is_array($list) && $list !== []) || (is_array($value) && $value !== []) || (! is_array($value) && ! self::isBlank($value));

                return $hasList ? null : __('data-lens::data-lens.filter_builder.issues.pick_option');

            default:
                return self::isBlank(FilterSentence::effectiveValue($data, 'value'))
                    ? __('data-lens::data-lens.filter_builder.issues.needs_value')
                    : null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function forAggregate(array $data): ?string
    {
        foreach (['relationship', 'aggregate_function', 'field', 'operator'] as $key) {
            if (blank($data[$key] ?? null)) {
                return __('data-lens::data-lens.filter_builder.issues.aggregate_incomplete');
            }
        }

        if (! AggregateExpressionBuilder::isAllowedAggregateFunction((string) $data['aggregate_function'])) {
            return __('data-lens::data-lens.filter_builder.issues.aggregate_incomplete');
        }

        $operator = (string) $data['operator'];

        if (in_array($operator, ['is_null', 'is_not_null'], true)) {
            return null;
        }

        if (in_array($operator, ['between', 'not_between'], true)) {
            return self::isBlank($data['value_start'] ?? null) || self::isBlank($data['value_end'] ?? null)
                ? __('data-lens::data-lens.filter_builder.issues.needs_both')
                : null;
        }

        return self::isBlank($data['value'] ?? null) ? __('data-lens::data-lens.filter_builder.issues.needs_value') : null;
    }

    /**
     * "error" when a value is present but wrong, "warning" when something is
     * simply missing.
     */
    public static function level(string $message): string
    {
        foreach (['range_order', 'date_range_order', 'whole_number'] as $key) {
            if ($message === __("data-lens::data-lens.filter_builder.issues.{$key}")) {
                return 'error';
            }
        }

        return 'warning';
    }

    private static function isBlank(mixed $value): bool
    {
        return in_array($value, [null, '', []], true);
    }

    /**
     * A stable fingerprint of what a condition means, ignoring form-only keys
     * and equivalent spellings (null vs "literal", a list in `value` vs
     * `value_array`), so opening a condition doesn't count as changing it.
     *
     * @param  array<string, mixed>  $expression
     */
    public static function fingerprint(array $expression): string
    {
        return md5((string) json_encode(self::meaning($expression)));
    }

    /**
     * @param  array<string, mixed>  $expression
     * @return array<string, mixed>
     */
    private static function meaning(array $expression): array
    {
        $type = $expression['type'] ?? null;
        $data = is_array($expression['data'] ?? null) ? $expression['data'] : [];

        if ($type === 'relationship_expression') {
            return [
                'type' => $type,
                'path' => FilterSentence::relationshipSegments($data),
                'condition' => FilterSentence::conditionType($data),
                'fields' => array_map(
                    fn ($field): array => is_array($field) ? self::meaning($field) : [],
                    array_values($data['fields'] ?? []),
                ),
            ];
        }

        if ($type === 'field_expression') {
            $list = $data['value_array'] ?? null;
            $value = FilterSentence::effectiveValue($data, 'value');

            if (is_array($list) && $list !== []) {
                $value = $list;
            }

            return [
                'type' => $type,
                'field' => $data['field'] ?? null,
                'operator' => $data['operator'] ?? null,
                'value' => self::scalar($value),
                'start' => self::scalar(FilterSentence::effectiveValue($data, 'value_start')),
                'end' => self::scalar(FilterSentence::effectiveValue($data, 'value_end')),
                'unit' => ConditionEditor::isRelative($data['operator'] ?? null) ? ($data['date_unit'] ?? null) : null,
                'source' => in_array($data['value_source'] ?? null, ['field', 'dynamic'], true) ? $data['value_source'] : 'literal',
                'value_field' => ($data['value_source'] ?? null) === 'field' ? ($data['value_field'] ?? null) : null,
                'value_dynamic' => ($data['value_source'] ?? null) === 'dynamic' ? ($data['value_dynamic'] ?? null) : null,
            ];
        }

        $meaning = $data;

        foreach (ConditionEditor::PROXY_KEYS as $key) {
            unset($meaning[$key]);
        }

        ksort($meaning);

        return ['type' => $type, 'data' => $meaning];
    }

    private static function scalar(mixed $value): mixed
    {
        if ($value === '' || $value === []) {
            return null;
        }

        if (is_array($value)) {
            return array_values(array_map(fn ($item): mixed => is_scalar($item) ? (string) $item : $item, $value));
        }

        return is_scalar($value) ? (string) $value : $value;
    }
}
