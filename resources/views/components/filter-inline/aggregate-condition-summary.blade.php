@props(['condition', 'model' => null])

@php
    use Padmission\DataLens\Support\Utils;

    $data = $condition['data'] ?? [];
    $aggregateFunction = $data['aggregate_function'] ?? 'COUNT';
    $relationship = $data['relationship'] ?? '';
    $field = $data['field'] ?? '*';
    $operator = $data['operator'] ?? '';
    $value = $data['value'] ?? '';
    $valueStart = $data['value_start'] ?? '';
    $valueEnd = $data['value_end'] ?? '';

    // Convert enum to string if needed
    if ($aggregateFunction instanceof \Padmission\DataLens\Enums\AggregateFunction) {
        $aggregateFunction = $aggregateFunction->value;
    }

    // Format values for display - aggregate values are typically numeric, so model/field may not be needed
    // but we pass them for consistency
    $formattedValue = Utils::formatFilterValue($value, $model, $field);
    $formattedValueStart = Utils::formatFilterValue($valueStart, $model, $field);
    $formattedValueEnd = Utils::formatFilterValue($valueEnd, $model, $field);

    $operatorLabel = match($operator) {
        'equals' => '=',
        'not_equals' => '≠',
        'greater_than' => '>',
        'less_than' => '<',
        'greater_than_or_equal' => '≥',
        'less_than_or_equal' => '≤',
        'between' => __('data-lens::data-lens.filters.between'),
        'not_between' => __('data-lens::data-lens.filters.not_between'),
        default => $operator
    };

    // Check if this is a range operator
    $isRangeOperator = in_array($operator, ['between', 'not_between']);

    // Build aggregate expression like "COUNT(*)", "COUNT(orders)", "COUNT(status)", or "SUM(orders.total)"
    if ($relationship) {
        $innerTarget = $field === '*' ? $relationship : $relationship . '.' . $field;
    } else {
        $innerTarget = $field === '*' ? '*' : $field;
    }
    $aggregateExpression = strtoupper($aggregateFunction) . "({$innerTarget})";
@endphp

<div class="text-sm">
    <div class="flex items-center gap-1.5 flex-wrap">
        <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-warning-50 dark:bg-warning-900/20 text-warning-700 dark:text-warning-400 rounded font-medium">
            <x-filament::icon icon="heroicon-m-calculator" class="w-3.5 h-3.5" />
            {{ __('data-lens::data-lens.filters.aggregate_filter') }}
        </span>
        <span class="text-gray-900 dark:text-gray-100 font-medium font-mono text-xs">{{ $aggregateExpression }}</span>
        @if($operator && !in_array($operator, ['is_null', 'is_not_null']))
            <span class="text-gray-500 dark:text-gray-400">{{ $operatorLabel }}</span>
            @if($isRangeOperator)
                <span class="text-gray-900 dark:text-gray-100 font-medium">{{ $formattedValueStart }}</span>
                <span class="text-gray-500 dark:text-gray-400">-</span>
                <span class="text-gray-900 dark:text-gray-100 font-medium">{{ $formattedValueEnd }}</span>
            @else
                <span class="text-gray-900 dark:text-gray-100 font-medium">{{ $formattedValue }}</span>
            @endif
        @endif
    </div>
</div>
