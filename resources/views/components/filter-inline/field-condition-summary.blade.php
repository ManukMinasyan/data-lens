@props(['condition', 'model' => null])

@php
    use Padmission\DataLens\Support\Utils;
    use Padmission\DataLens\Enums\DateTimeUnit;

    $data = $condition['data'] ?? [];
    $field = $data['field'] ?? __('data-lens::data-lens.filters.unknown_field');
    $operator = $data['operator'] ?? '';
    $value = $data['value'] ?? $data['value_array'] ?? '';
    $valueStart = $data['value_start'] ?? '';
    $valueEnd = $data['value_end'] ?? '';
    $dateUnit = $data['date_unit'] ?? null;
    $valueSource = $data['value_source'] ?? 'literal';

    // Format values for display with model context for proper date/datetime formatting
    $formattedValue = Utils::formatFilterValue($value, $model, $field);
    $formattedValueStart = Utils::formatFilterValue($valueStart, $model, $field);
    $formattedValueEnd = Utils::formatFilterValue($valueEnd, $model, $field);

    // Non-literal value sources compare against another column or a registered
    // dynamic value rather than a typed-in literal — show that reference instead.
    $sourceReference = null;
    if ($valueSource === 'field') {
        $sourceReference = $data['value_field'] ?? '';
    } elseif ($valueSource === 'dynamic') {
        $dynamicName = $data['value_dynamic'] ?? '';
        $sourceReference = $dynamicName === ''
            ? ''
            : (\Padmission\DataLens\DataLens::getFilterValue($dynamicName)?->getLabel() ?? $dynamicName);
    }

    // Check if this is a range operator
    $isRangeOperator = in_array($operator, ['between', 'not_between']);

    // Check if this is a relative date operator
    $isRelativeDateOperator = in_array($operator, ['in_the_last', 'in_the_next', 'last_x_days', 'last_x_weeks', 'last_x_months', 'next_x_days', 'next_x_weeks', 'next_x_months']);

    // Check if this is a valueless operator (operators that don't require a value input)
    $isValuelessOperator = in_array($operator, [
        'is_null', 'is_not_null',
        'today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year',
        'is_true', 'is_false',
        'is_empty', 'is_not_empty'
    ]);

    $operatorLabel = match($operator) {
        'equals' => '=',
        'not_equals' => '≠',
        'contains' => __('data-lens::data-lens.filters.contains'),
        'starts_with' => __('data-lens::data-lens.filters.starts_with'),
        'ends_with' => __('data-lens::data-lens.filters.ends_with'),
        'greater_than' => '>',
        'less_than' => '<',
        'greater_than_or_equal' => '≥',
        'less_than_or_equal' => '≤',
        'between' => __('data-lens::data-lens.filters.between'),
        'not_between' => __('data-lens::data-lens.filters.not_between'),
        'is_null' => __('data-lens::data-lens.filters.is_null'),
        'is_not_null' => __('data-lens::data-lens.filters.is_not_null'),
        'is_true' => __('data-lens::data-lens.enums.conditions.boolean.is_true'),
        'is_false' => __('data-lens::data-lens.enums.conditions.boolean.is_false'),
        'is_empty' => __('data-lens::data-lens.enums.conditions.text.is_empty'),
        'is_not_empty' => __('data-lens::data-lens.enums.conditions.text.is_not_empty'),
        'today' => __('data-lens::data-lens.enums.conditions.date.today'),
        'yesterday' => __('data-lens::data-lens.enums.conditions.date.yesterday'),
        'this_week' => __('data-lens::data-lens.enums.conditions.date.this_week'),
        'last_week' => __('data-lens::data-lens.enums.conditions.date.last_week'),
        'this_month' => __('data-lens::data-lens.enums.conditions.date.this_month'),
        'last_month' => __('data-lens::data-lens.enums.conditions.date.last_month'),
        'this_year' => __('data-lens::data-lens.enums.conditions.date.this_year'),
        'last_year' => __('data-lens::data-lens.enums.conditions.date.last_year'),
        'in' => 'in',
        'not_in' => 'not in',
        'in_the_last' => __('data-lens::data-lens.enums.conditions.date.in_the_last'),
        'in_the_next' => __('data-lens::data-lens.enums.conditions.date.in_the_next'),
        default => $operator
    };

    // Format relative date display
    if ($isRelativeDateOperator && is_numeric($value) && $dateUnit) {
        $amount = (int) $value;
        $unit = DateTimeUnit::tryFrom($dateUnit);
        if ($unit) {
            $unitLabel = $amount === 1 ? $unit->singularLabel() : $unit->label();
            $formattedValue = "{$amount} {$unitLabel}";
        }
    }
@endphp

<div class="text-sm">
    <div class="flex items-center gap-1.5 flex-wrap">
        <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-primary-50 dark:bg-primary-900/20 text-primary-700 dark:text-primary-400 rounded font-medium">
            <x-filament::icon icon="heroicon-m-rectangle-stack" class="w-3.5 h-3.5" />
            {{ __('data-lens::data-lens.filters.field_filter') }}
        </span>
        <span class="text-gray-900 dark:text-gray-100 font-medium">{{ $field }}</span>
        <span class="text-gray-500 dark:text-gray-400">{{ $operatorLabel }}</span>
        @if(!$isValuelessOperator)
            @if($sourceReference !== null)
                <span class="text-gray-900 dark:text-gray-100 font-medium">{{ Str::limit($sourceReference, 40) }}</span>
            @elseif($isRangeOperator)
                <span class="text-gray-900 dark:text-gray-100 font-medium">"{{ Str::limit($formattedValueStart, 40) }}"</span>
                <span class="text-gray-500 dark:text-gray-400">-</span>
                <span class="text-gray-900 dark:text-gray-100 font-medium">"{{ Str::limit($formattedValueEnd, 40) }}"</span>
            @else
                <span class="text-gray-900 dark:text-gray-100 font-medium">"{{ Str::limit($formattedValue, 40) }}"</span>
            @endif
        @endif
    </div>
</div>
