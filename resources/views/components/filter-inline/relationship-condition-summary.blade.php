@props(['condition', 'model' => null])

@php
    $data = $condition['data'] ?? [];
    $conditionType = $data['condition_type'] ?? $data['type'] ?? 'has'; // Support both new and old field names

    // Build relationship path
    $relationshipPath = '';
    if (!empty($data['relationship'])) {
        $relationshipPath = $data['relationship'];
    } else {
        $parts = [];
        if (!empty($data['parent_relationship'])) $parts[] = $data['parent_relationship'];
        if (!empty($data['child_relationship'])) $parts[] = $data['child_relationship'];
        if (!empty($data['third_level_relationship'])) $parts[] = $data['third_level_relationship'];
        $relationshipPath = implode(' → ', $parts);
    }

    $fieldConditions = $data['fields'] ?? [];
    $fieldCount = count($fieldConditions);

    $typeLabel = $conditionType === 'has'
        ? __('data-lens::data-lens.filters.has')
        : __('data-lens::data-lens.filters.doesnt_have');
@endphp

<div class="text-sm space-y-1">
    <div class="flex items-center gap-1.5 flex-wrap">
        <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-success-50 dark:bg-success-900/20 text-success-700 dark:text-success-400 rounded font-medium">
            <x-filament::icon icon="heroicon-m-link" class="w-3.5 h-3.5" />
            {{ __('data-lens::data-lens.filters.relationship_filter') }}
        </span>
        <span class="text-gray-900 dark:text-gray-100 font-medium">{{ $relationshipPath }}</span>
        <span class="text-gray-500 dark:text-gray-400 text-xs">({{ $typeLabel }})</span>
    </div>

    @if($fieldCount > 0)
        <div class="flex items-center gap-1 text-xs text-gray-600 dark:text-gray-400 pl-1">
            <x-filament::icon icon="heroicon-m-funnel" class="w-3 h-3" />
            <span>{{ trans_choice('data-lens::data-lens.filters.n_field_conditions', $fieldCount, ['count' => $fieldCount]) }}</span>
        </div>
    @endif
</div>
