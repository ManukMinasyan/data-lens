<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use Carbon\Carbon;
use Illuminate\Support\Str;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\Utils\FilterTextRepresentation;
use Padmission\DataLens\Services\CustomFieldOptionsService;
use Padmission\DataLens\Services\EnumService;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Throwable;

/**
 * Turns a stored condition into the plain-English sentence the outline shows.
 *
 * A sentence is a list of segments, each `['text' => string, 'role' => string]`
 * where role is one of `field`, `operator`, `value`, `reference` or `missing`,
 * so the view can style the parts differently. Use {@see self::plain()} for a
 * single string.
 */
final class FilterSentence
{
    private const array RELATIVE_OPERATORS = [
        'in_the_last', 'in_the_next',
        'last_x_days', 'last_x_weeks', 'last_x_months',
        'next_x_days', 'next_x_weeks', 'next_x_months',
    ];

    private const array RANGE_OPERATORS = ['between', 'not_between'];

    private const array LIST_OPERATORS = ['in', 'not_in'];

    /**
     * @param  array<string, mixed>  $expression
     * @return array<int, array{text: string, role: string}>
     */
    public static function forExpression(array $expression, ?string $model): array
    {
        $data = is_array($expression['data'] ?? null) ? $expression['data'] : [];

        return match ($expression['type'] ?? null) {
            'field_expression' => self::forField($data, $model),
            'relationship_expression' => self::forRelationshipHeading($data, $model),
            'aggregate_expression' => self::forAggregate($expression, $model),
            default => [self::segment(__('data-lens::data-lens.filter_builder.sentence.unknown_condition'), 'missing')],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{text: string, role: string}>
     */
    public static function forField(array $data, ?string $model): array
    {
        $field = $data['field'] ?? null;

        if (blank($field)) {
            return [self::segment(__('data-lens::data-lens.filter_builder.sentence.choose_field'), 'missing')];
        }

        $type = FieldCatalog::type($field, $model);
        $operator = (string) ($data['operator'] ?? '');
        $segments = [self::segment(FieldCatalog::fieldLabel($field, $model), 'field')];

        if ($operator === '') {
            $segments[] = self::segment(' ' . __('data-lens::data-lens.filter_builder.sentence.choose_condition'), 'missing');

            return $segments;
        }

        $segments[] = self::segment(' ' . self::operatorLabel($type, $operator), 'operator');

        if (! FilterTypeResolver::conditionRequiresValue($operator)) {
            return $segments;
        }

        $valueSegments = self::valueSegments($data, $type, $operator, $model, (string) $field);

        if ($valueSegments !== []) {
            $segments[] = self::segment(' ', 'operator');
            array_push($segments, ...$valueSegments);
        }

        return $segments;
    }

    /**
     * Heading for a related-records condition: "Has a unit where…",
     * "Has no units".
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array{text: string, role: string}>
     */
    public static function forRelationshipHeading(array $data, ?string $model, bool $plural = false): array
    {
        $verb = $plural ? 'have' : 'has';

        $segments = self::relationshipSegments($data);

        if ($segments === []) {
            return [self::segment(__('data-lens::data-lens.filter_builder.sentence.choose_relationship'), 'missing')];
        }

        $label = FieldCatalog::relationshipPathLabel($model, $segments);
        $noun = FieldCatalog::noun($label);
        $has = self::conditionType($data) !== 'doesnt_have';
        $hasConditions = ($data['fields'] ?? []) !== [];

        if ($hasConditions) {
            return [
                self::segment($has
                    ? __("data-lens::data-lens.filter_builder.sentence.{$verb}_a", ['article' => FieldCatalog::article($noun)])
                    : __("data-lens::data-lens.filter_builder.sentence.{$verb}_no"), 'operator'),
                self::segment(' ' . $noun, 'value'),
            ];
        }

        return [
            self::segment($has
                ? __("data-lens::data-lens.filter_builder.sentence.{$verb}_any")
                : __("data-lens::data-lens.filter_builder.sentence.{$verb}_no"), 'operator'),
            self::segment(' ' . Str::lower(Str::afterLast($label, ' › ')), 'value'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    public static function relationshipSegments(array $data): array
    {
        // Same precedence as RelationshipExpression::getFullRelationshipPath().
        if (filled($data['relationship'] ?? null)) {
            return explode('.', (string) $data['relationship']);
        }

        $segments = [];

        foreach (['parent_relationship', 'child_relationship', 'third_level_relationship'] as $key) {
            if (blank($data[$key] ?? null)) {
                break;
            }

            $segments[] = (string) $data[$key];
        }

        return $segments;
    }

    /**
     * Mirrors RelationshipFilterStrategy: anything other than "has" (after
     * defaulting a missing value to "has") runs as "doesn't have".
     *
     * @param  array<string, mixed>  $data
     */
    public static function conditionType(array $data): string
    {
        return ($data['condition_type'] ?? 'has') === 'has' ? 'has' : 'doesnt_have';
    }

    public static function relatedModel(array $data, ?string $model): ?string
    {
        $segments = self::relationshipSegments($data);

        return $segments === [] ? null : FieldCatalog::relatedModel($model, implode('.', $segments));
    }

    /**
     * @param  array<string, mixed>  $expression
     * @return array<int, array{text: string, role: string}>
     */
    private static function forAggregate(array $expression, ?string $model): array
    {
        try {
            $text = html_entity_decode(strip_tags(FilterTextRepresentation::forExpression($expression, $model)));
        } catch (Throwable) {
            $text = __('data-lens::data-lens.filter_builder.sentence.aggregate');
        }

        return [self::segment($text, 'value')];
    }

    /**
     * @param  array<int, array{text: string, role: string}>  $segments
     */
    public static function plain(array $segments): string
    {
        return trim(implode('', array_column($segments, 'text')));
    }

    /**
     * @param  array<string, mixed>  $expression
     */
    public static function plainForExpression(array $expression, ?string $model, bool $plural = false): string
    {
        $text = ($expression['type'] ?? null) === 'relationship_expression'
            ? self::plain(self::forRelationshipHeading(is_array($expression['data'] ?? null) ? $expression['data'] : [], $model, $plural))
            : self::plain(self::forExpression($expression, $model));

        if (($expression['type'] ?? null) !== 'relationship_expression') {
            return $text;
        }

        $relatedModel = self::relatedModel($expression['data'] ?? [], $model);
        $conditions = array_map(
            fn (array $condition): string => self::plain(self::forField($condition['data'] ?? [], $relatedModel)),
            array_values(array_filter($expression['data']['fields'] ?? [], is_array(...))),
        );

        return $conditions === []
            ? $text
            : $text . ' ' . __('data-lens::data-lens.filter_builder.sentence.where') . ' ' . implode(' ' . __('data-lens::data-lens.filter_builder.sentence.and') . ' ', $conditions);
    }

    public static function operatorLabel(string $type, string $operator): string
    {
        $key = "data-lens::data-lens.filter_builder.operators.{$type}.{$operator}";
        $label = __($key);

        if ($label !== $key) {
            return $label;
        }

        try {
            $conditions = FilterType::from($type)->getConditions();

            if (isset($conditions[$operator])) {
                return Str::lower((string) $conditions[$operator]);
            }
        } catch (Throwable) {
            // Fall through to a readable version of the key.
        }

        return str_replace('_', ' ', $operator);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{text: string, role: string}>
     */
    private static function valueSegments(array $data, string $type, string $operator, ?string $model, string $field): array
    {
        $source = $data['value_source'] ?? null;

        if ($source === 'field') {
            return filled($data['value_field'] ?? null)
                ? [self::segment(FieldCatalog::fieldLabel($data['value_field'], $model), 'reference')]
                : [self::missing()];
        }

        if ($source === 'dynamic') {
            $name = $data['value_dynamic'] ?? null;

            if (blank($name)) {
                return [self::missing()];
            }

            $label = DataLens::getFilterValue((string) $name)?->getLabel() ?? Str::headline((string) $name);

            return [self::segment(Str::lcfirst($label), 'reference')];
        }

        $value = self::effectiveValue($data, 'value');

        if (in_array($operator, self::RELATIVE_OPERATORS, true)) {
            if (! is_numeric($value)) {
                return [self::missing()];
            }

            $amount = (int) $value;
            $unit = in_array($operator, ['in_the_last', 'in_the_next'], true)
                ? (DateTimeUnit::tryFrom((string) ($data['date_unit'] ?? 'days')) ?? DateTimeUnit::DAYS)
                : self::legacyRelativeUnit($operator);

            return [self::segment($amount . ' ' . Str::lower($amount === 1 ? $unit->singularLabel() : $unit->label()), 'value')];
        }

        if (in_array($operator, self::RANGE_OPERATORS, true)) {
            $start = self::effectiveValue($data, 'value_start');
            $end = self::effectiveValue($data, 'value_end');

            if (blank($start) || blank($end)) {
                return [self::missing()];
            }

            return [
                self::segment(self::formatScalar($start, $type, $model, $field), 'value'),
                self::segment(' ' . __('data-lens::data-lens.filter_builder.sentence.and') . ' ', 'operator'),
                self::segment(self::formatScalar($end, $type, $model, $field), 'value'),
            ];
        }

        $list = $data['value_array'] ?? null;

        if (in_array($operator, self::LIST_OPERATORS, true) || is_array($value) || (is_array($list) && $list !== [])) {
            $values = is_array($list) && $list !== [] ? $list : (is_array($value) ? $value : (blank($value) ? [] : [$value]));

            if ($values === []) {
                return [self::missing()];
            }

            $labels = array_map(fn ($item): string => self::formatScalar($item, $type, $model, $field), array_values($values));

            $text = count($labels) > 3
                ? implode(', ', array_slice($labels, 0, 2)) . ' ' . __('data-lens::data-lens.filter_builder.sentence.and_more', ['count' => count($labels) - 2])
                : implode(', ', $labels);

            return [self::segment($text, 'value')];
        }

        if (blank($value) && $value !== 0 && $value !== '0') {
            return [self::missing()];
        }

        return [self::segment(self::formatScalar($value, $type, $model, $field), 'value')];
    }

    /**
     * The query engine reads a date condition's legacy `date_value*` keys
     * before `value*`, so the sentence does the same.
     *
     * @param  array<string, mixed>  $data
     */
    public static function effectiveValue(array $data, string $key): mixed
    {
        $legacy = 'date_' . $key;

        if (filled($data[$legacy] ?? null)) {
            return $data[$legacy];
        }

        return $data[$key] ?? null;
    }

    private static function legacyRelativeUnit(string $operator): DateTimeUnit
    {
        return match (true) {
            str_ends_with($operator, '_weeks') => DateTimeUnit::WEEKS,
            str_ends_with($operator, '_months') => DateTimeUnit::MONTHS,
            default => DateTimeUnit::DAYS,
        };
    }

    private static function formatScalar(mixed $value, string $type, ?string $model, string $field): string
    {
        if (is_bool($value)) {
            return $value ? __('data-lens::data-lens.filters.true') : __('data-lens::data-lens.filters.false');
        }

        if (is_array($value)) {
            return implode(', ', array_map(fn ($item): string => self::formatScalar($item, $type, $model, $field), $value));
        }

        $string = (string) $value;

        if ($type === FilterType::SELECT->value && $model !== null) {
            $label = self::optionLabel($string, $model, $field);

            if ($label !== null) {
                return $label;
            }
        }

        if ($type === FilterType::DATE->value) {
            return self::formatDate($string);
        }

        if ($type === FilterType::TEXT->value) {
            return '“' . $string . '”';
        }

        return $string;
    }

    private static function optionLabel(string $value, string $model, string $field): ?string
    {
        try {
            $enumClass = FilterTypeResolver::getEnumClass($model, $field);

            if (filled($enumClass)) {
                $options = EnumService::getEnumValues($enumClass)->all();
            } elseif (ModelService::isCustomField($field)) {
                $options = CustomFieldOptionsService::getOptions($model, $field);
            } else {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        $label = $options[$value] ?? null;

        return $label === null ? null : (string) $label;
    }

    private static function formatDate(string $value): string
    {
        try {
            $date = Carbon::parse($value);
        } catch (Throwable) {
            return $value;
        }

        $hasTime = preg_match('/\d{1,2}:\d{2}/', $value) === 1 && $date->format('H:i:s') !== '00:00:00';

        return $date->format($hasTime ? 'M j, Y g:i A' : 'M j, Y');
    }

    private static function missing(): array
    {
        return self::segment('…', 'missing');
    }

    /**
     * @return array{text: string, role: string}
     */
    private static function segment(string $text, string $role): array
    {
        return ['text' => $text, 'role' => $role];
    }
}
