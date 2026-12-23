<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Allowlist;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\Builder\FilterIssues;
use Padmission\DataLens\Filters\Builder\FilterSentence;
use Padmission\DataLens\Filters\Builder\FilterTree;
use Padmission\DataLens\Services\FilterTypeResolver;

/**
 * Checks filter conditions against an allowlist before they reach the query
 * engine, which applies whatever it's given.
 *
 * validate() is for conditions about to be queried or stored: it fails closed
 * on anything incomplete, unlisted, over a limit or malformed, and returns
 * the conditions rebuilt from only the keys the engine reads. draftIssues()
 * is for the builder while someone is still editing: it reports each problem
 * on the condition that has it, so the rest of the draft stays usable.
 */
final readonly class FilterConditionValidator
{
    private const array LOGIC = [FilterTree::AND, FilterTree::OR];

    private const array CONDITION_TYPES = ['has', 'doesnt_have'];

    private const array DATE_UNITS = ['days', 'weeks', 'months', 'quarters', 'years'];

    private const int MAX_ID_LENGTH = 100;

    private const int MAX_RELATIVE_AMOUNT = 10000;

    /**
     * Keys a draft condition may hold besides `field`, as single strings.
     */
    private const array DRAFT_STRING_KEYS = ['operator', 'value_source', 'value_field', 'value_dynamic', 'date_unit'];

    /**
     * Value keys a draft condition may hold, including the builder's
     * form-only proxies. Only the first three may hold lists.
     */
    private const array DRAFT_LIST_KEYS = ['value', 'value_array', 'select_value'];

    private const array DRAFT_VALUE_KEYS = [
        'value', 'value_array', 'select_value', 'value_start', 'value_end',
        'date_value', 'date_value_start', 'date_value_end',
        'text_value', 'number_value', 'number_value_start', 'number_value_end', 'relative_date_value',
    ];

    private FilterLimits $limits;

    public function __construct(
        private FilterAllowlist $allowlist,
        private string $errorKey = 'filters',
        private string $defaultLogic = FilterTree::OR,
    ) {
        $this->limits = $allowlist->limits();
    }

    /**
     * @param  mixed  $state  `['filters' => [...], 'global_logic_operator' => 'and'|'or']`. A missing
     *                        operator means the constructor's default logic, "or" unless the host
     *                        says otherwise, as it does for stored reports. A key that is present
     *                        but null is refused rather than read as its default.
     * @return array{filters: array<int, array<string, mixed>>, global_logic_operator: string}
     *
     * @throws ValidationException
     */
    public function validate(mixed $state): array
    {
        $this->require(is_array($state), 'invalid');

        $filters = array_key_exists('filters', $state) ? $state['filters'] : [];
        $logic = array_key_exists('global_logic_operator', $state) ? $state['global_logic_operator'] : $this->defaultLogic;

        $this->require(is_array($filters), 'invalid');
        $this->require(count($filters) <= $this->limits->groups, 'too_many_groups', ['max' => $this->limits->groups]);
        $this->require(in_array($logic, self::LOGIC, true), 'choose_logic');

        $count = 0;
        $groups = [];

        foreach ($filters as $group) {
            $this->require(is_array($group) && ($group['type'] ?? null) === 'filter_group' && is_array($group['data'] ?? null), 'group_invalid');
            $this->requireId($group);

            $data = $group['data'];
            $expressions = $data['expressions'] ?? null;

            $this->require(in_array($data['logic_operator'] ?? null, self::LOGIC, true), 'choose_group_logic');
            $this->require(is_array($expressions) && $expressions !== [], 'group_empty');

            $conditions = [];

            foreach ($expressions as $expression) {
                $conditions[] = $this->expression($expression, $this->allowlist->model(), $count, related: false, draft: false);
            }

            $groups[] = ['type' => 'filter_group', 'data' => ['logic_operator' => $data['logic_operator'], 'expressions' => $conditions]];
        }

        return ['filters' => $groups, 'global_logic_operator' => $logic];
    }

    public function passes(mixed $state): bool
    {
        try {
            $this->validate($state);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Problems in a draft the builder is editing, keyed by outline path
     * (`g0.e1`, `g0.e1.f0`). Incomplete conditions aren't reported here;
     * the builder's own issues cover them.
     *
     * @return array<string, string>
     */
    public function draftIssues(FilterTree $tree): array
    {
        $issues = [];
        $count = 0;

        foreach ($tree->groups as $i => $group) {
            // FilterTree reads unknown group logic as its default, but stores it as written.
            if (! in_array($group['data']['logic_operator'] ?? null, self::LOGIC, true) && $tree->expressions($i) !== []) {
                $issues["g{$i}.e0"] = $this->message('choose_group_logic');
            }

            foreach ($tree->expressions($i) as $j => $expression) {
                $path = "g{$i}.e{$j}";

                if ($i >= $this->limits->groups) {
                    $issues[$path] = $this->message('too_many_groups', ['max' => $this->limits->groups]);
                    $count += 1 + (is_array($expression['data']['fields'] ?? null) ? count($expression['data']['fields']) : 0);

                    continue;
                }

                if (($expression['type'] ?? null) !== 'relationship_expression') {
                    $this->collect($issues, $path, function () use ($expression, &$count): array {
                        return $this->expression($expression, $this->allowlist->model(), $count, related: false, draft: true);
                    });

                    continue;
                }

                $relationship = null;
                $this->collect($issues, $path, function () use ($expression, &$count, &$relationship): array {
                    $this->require(++$count <= $this->limits->conditions, 'too_many_conditions', ['max' => $this->limits->conditions]);

                    return $relationship = $this->relationship($expression, draft: true);
                });

                if ($relationship === null) {
                    $count += is_array($expression['data']['fields'] ?? null) ? count($expression['data']['fields']) : 0;

                    continue;
                }

                foreach ($relationship['fields'] as $k => $field) {
                    $this->collect($issues, "{$path}.f{$k}", function () use ($field, $relationship, &$count): array {
                        return $this->expression($field, $relationship['model'], $count, related: true, draft: true);
                    });
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, string>  $issues
     * @param  callable(): array<string, mixed>  $check
     */
    private function collect(array &$issues, string $path, callable $check): void
    {
        try {
            $check();
        } catch (ValidationException $e) {
            $issues[$path] = (string) collect($e->errors())->flatten()->first();
        }
    }

    /**
     * @param  class-string  $model
     * @return array<string, mixed>
     */
    private function expression(mixed $expression, string $model, int &$count, bool $related, bool $draft): array
    {
        $this->require(++$count <= $this->limits->conditions, 'too_many_conditions', ['max' => $this->limits->conditions]);
        $this->require(is_array($expression) && is_array($expression['data'] ?? null), 'condition_invalid');
        $this->requireId($expression);

        $type = $expression['type'] ?? null;
        $data = $expression['data'];

        if ($type === 'relationship_expression' && ! $related) {
            $relationship = $this->relationship($expression, $draft);
            $fields = [];

            foreach ($relationship['fields'] as $field) {
                $fields[] = $this->expression($field, $relationship['model'], $count, related: true, draft: $draft);
            }

            return ['type' => 'relationship_expression', 'data' => [
                'relationship' => $relationship['path'],
                'condition_type' => $data['condition_type'] ?? null,
                'fields' => $fields,
            ]];
        }

        $this->require(! isset($data['settings']) || $data['settings'] === [], 'condition_unsupported');
        $this->require($type === 'field_expression', 'condition_unsupported');

        return $draft
            ? $this->draftFieldExpression($expression, $model)
            : $this->fieldExpression($data, $model);
    }

    /**
     * @return array{path: string, model: class-string, fields: array<int, mixed>}
     */
    private function relationship(mixed $expression, bool $draft): array
    {
        $this->require(is_array($expression) && is_array($expression['data'] ?? null), 'condition_invalid');
        $this->requireId($expression);

        $data = $expression['data'];
        $this->require(! isset($data['settings']) || $data['settings'] === [], 'condition_unsupported');

        $path = $this->relationshipPath($data);
        $fields = $data['fields'] ?? [];

        $this->require(
            in_array($data['condition_type'] ?? null, self::CONDITION_TYPES, true) || ($draft && blank($data['condition_type'] ?? null)),
            'choose_condition_type',
        );
        $this->require(is_array($fields), 'condition_invalid');

        return ['path' => $path, 'model' => $this->allowlist->relationships()[$path]['model'], 'fields' => array_values($fields)];
    }

    /**
     * The relationship's dot path, when every spelling of it in the
     * condition agrees and the allowlist lists it.
     *
     * @param  array<string, mixed>  $data
     */
    private function relationshipPath(array $data): string
    {
        $canonical = $data['relationship'] ?? null;
        $this->require($canonical === null || is_string($canonical), 'relationship_unavailable');

        $segments = [];
        $ended = false;

        foreach (['parent_relationship', 'child_relationship', 'third_level_relationship'] as $key) {
            $segment = $data[$key] ?? null;
            $this->require($segment === null || is_string($segment), 'relationship_unavailable');

            if ($segment === null || $segment === '') {
                $ended = true;

                continue;
            }

            $this->require(! $ended, 'relationship_unavailable');
            $segments[] = $segment;
        }

        $segmented = implode('.', $segments);
        $this->require(blank($canonical) || $segmented === '' || $canonical === $segmented, 'relationship_unavailable');

        $segments = FilterSentence::relationshipSegments($data);
        $relationships = $this->allowlist->relationships();

        foreach (array_keys($segments) as $depth) {
            $this->require(isset($relationships[implode('.', array_slice($segments, 0, $depth + 1))]), 'relationship_unavailable');
        }

        $path = implode('.', $segments);
        $this->require($path !== '', 'relationship_unavailable');

        return $path;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  class-string  $model
     * @return array<string, mixed>
     */
    private function fieldExpression(array $data, string $model): array
    {
        $field = $data['field'] ?? null;
        $this->require(is_string($field) && array_key_exists($field, $this->allowlist->fields($model)), 'field_unavailable');

        $operator = $data['operator'] ?? null;
        $this->require(is_string($operator) && array_key_exists($operator, $this->allowlist->operators($model, $field)), 'operator_unavailable');

        $source = $data['value_source'] ?? 'literal';
        $this->require(is_string($source) && array_key_exists($source, $this->allowlist->sources($model, $field, $operator)), 'source_unavailable');

        $result = ['field' => $field, 'operator' => $operator, 'value_source' => $source];

        if ($source === 'field') {
            $comparison = $data['value_field'] ?? null;
            $this->require(is_string($comparison) && array_key_exists($comparison, $this->allowlist->comparisonFields($model, $field)), 'compare_field_unavailable');

            return ['type' => 'field_expression', 'data' => $result + ['value_field' => $comparison]];
        }

        if ($source === 'dynamic') {
            $dynamic = $data['value_dynamic'] ?? null;
            $this->require(is_string($dynamic) && array_key_exists($dynamic, $this->allowlist->dynamicValues($model, $field)), 'dynamic_unavailable');

            $resolved = DataLens::getFilterValue($dynamic)?->resolve();
            $this->require($resolved !== null && $resolved !== '', 'dynamic_unresolved');

            return ['type' => 'field_expression', 'data' => $result + ['value_dynamic' => $dynamic]];
        }

        if (! FilterTypeResolver::conditionRequiresValue($operator)) {
            return ['type' => 'field_expression', 'data' => $result];
        }

        $type = FilterTypeResolver::resolve($field, $model);

        if (in_array($operator, ['between', 'not_between'], true)) {
            $start = $data['value_start'] ?? null;
            $end = $data['value_end'] ?? null;
            $this->value($start, $type);
            $this->value($end, $type);
            $this->require(
                $type === FilterType::DATE ? strtotime((string) $start) <= strtotime((string) $end) : (float) $start <= (float) $end,
                'range_order',
            );

            return ['type' => 'field_expression', 'data' => $result + ['value_start' => $start, 'value_end' => $end]];
        }

        if (in_array($operator, ['in_the_last', 'in_the_next'], true)) {
            $value = $data['value'] ?? null;
            $this->require(
                (is_string($value) || is_int($value))
                    && filter_var($value, FILTER_VALIDATE_INT) !== false
                    && (int) $value >= 1
                    && (int) $value <= self::MAX_RELATIVE_AMOUNT,
                'whole_number',
                ['max' => number_format(self::MAX_RELATIVE_AMOUNT)],
            );

            $unit = $data['date_unit'] ?? null;
            $this->require(in_array($unit, self::DATE_UNITS, true), 'date_unit');

            return ['type' => 'field_expression', 'data' => $result + ['value' => $value, 'date_unit' => $unit]];
        }

        if ($type === FilterType::SELECT) {
            $this->require(! isset($data['value_array']) || is_array($data['value_array']), 'choices', ['max' => $this->limits->choices]);

            $value = empty($data['value_array']) ? ($data['value'] ?? null) : $data['value_array'];
            $this->require(is_array($value) && $value !== [] && count($value) <= $this->limits->choices, 'choices', ['max' => $this->limits->choices]);

            $options = array_map(strval(...), array_keys($this->allowlist->choices($model, $field)));

            foreach ($value as $item) {
                $this->require((is_string($item) || is_int($item)) && in_array((string) $item, $options, true), 'choice_unavailable');
            }

            return ['type' => 'field_expression', 'data' => $result + ['value' => array_values($value)]];
        }

        $value = $data['value'] ?? null;
        $this->value($value, $type);

        return ['type' => 'field_expression', 'data' => $result + ['value' => $value]];
    }

    /**
     * A draft keeps every key the builder uses, so it's returned as is once
     * its field, choices and value sizes are known to be allowed. Once the
     * builder considers the condition complete, it must also pass the same
     * checks validate() applies, so nothing the builder lets someone save is
     * refused when it's queried.
     *
     * @param  array<string, mixed>  $expression
     * @param  class-string  $model
     * @return array<string, mixed>
     */
    private function draftFieldExpression(array $expression, string $model): array
    {
        $data = $expression['data'];
        $field = $data['field'] ?? null;

        if (blank($field)) {
            return $expression;
        }

        $this->require(is_string($field) && array_key_exists($field, $this->allowlist->fields($model)), 'field_unavailable');

        foreach (self::DRAFT_STRING_KEYS as $key) {
            $value = $data[$key] ?? null;
            $this->require($value === null || (is_string($value) && mb_strlen($value) <= $this->limits->valueLength), 'condition_invalid');
        }

        foreach (self::DRAFT_VALUE_KEYS as $key) {
            $value = $data[$key] ?? null;

            if (! is_array($value)) {
                $this->require($value === null || is_scalar($value), 'condition_invalid');
                $this->require(! is_scalar($value) || mb_strlen((string) $value) <= $this->limits->valueLength, 'value_too_long', ['max' => number_format($this->limits->valueLength)]);

                continue;
            }

            $this->require(in_array($key, self::DRAFT_LIST_KEYS, true) && count($value) <= $this->limits->choices, 'choices', ['max' => $this->limits->choices]);

            foreach ($value as $item) {
                $this->require(is_scalar($item) || $item === null, 'condition_invalid');
                $this->require(mb_strlen((string) $item) <= $this->limits->valueLength, 'value_too_long', ['max' => number_format($this->limits->valueLength)]);
            }
        }

        $operator = $data['operator'] ?? null;
        $this->require(blank($operator) || array_key_exists($operator, $this->allowlist->operators($model, $field)), 'operator_unavailable');

        $source = $data['value_source'] ?? null;
        $this->require(blank($source) || array_key_exists($source, $this->allowlist->sources($model, $field, $operator)), 'source_unavailable');

        if (filled($data['value_field'] ?? null)) {
            $this->require(array_key_exists($data['value_field'], $this->allowlist->comparisonFields($model, $field)), 'compare_field_unavailable');
        }

        if (filled($data['value_dynamic'] ?? null)) {
            $this->require(array_key_exists($data['value_dynamic'], $this->allowlist->dynamicValues($model, $field)), 'dynamic_unavailable');
        }

        if (FilterIssues::forField($data, $model) === null) {
            $this->fieldExpression([
                ...$data,
                'value' => FilterSentence::effectiveValue($data, 'value'),
                'value_start' => FilterSentence::effectiveValue($data, 'value_start'),
                'value_end' => FilterSentence::effectiveValue($data, 'value_end'),
            ], $model);
        }

        return $expression;
    }

    private function value(mixed $value, FilterType $type): void
    {
        $this->require((is_string($value) || is_int($value) || is_float($value)) && $value !== '', 'needs_value');
        $this->require(mb_strlen((string) $value) <= $this->limits->valueLength, 'value_too_long', ['max' => number_format($this->limits->valueLength)]);

        if ($type === FilterType::NUMBER) {
            $this->require(is_numeric($value) && is_finite((float) $value), 'invalid_number');
        }

        if ($type === FilterType::DATE) {
            $this->require(
                is_string($value)
                    && preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $value) === 1
                    && Validator::make(['value' => $value], ['value' => ['date']])->passes(),
                'invalid_date',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function requireId(array $node): void
    {
        $this->require(! isset($node['id']) || (is_string($node['id']) && strlen($node['id']) <= self::MAX_ID_LENGTH), 'condition_invalid');
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    private function require(bool $condition, string $key, array $replace = []): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$this->errorKey => $this->message($key, $replace)]);
        }
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    private function message(string $key, array $replace = []): string
    {
        return (string) __("data-lens::data-lens.filter_builder.allowlist.{$key}", $replace);
    }
}
