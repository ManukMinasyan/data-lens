@props(['condition', 'index', 'statePath', 'model' => null, 'editAction' => null, 'deleteAction' => null])

@php
    $conditionType = $condition['type'] ?? null;
@endphp

<div class="flex items-center gap-3 px-4 py-3 rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 hover:border-primary-500 dark:hover:border-primary-600 hover:shadow-sm transition-all min-h-[60px]">
    {{-- Condition Summary --}}
    <div class="flex-1 min-w-0">
        @switch($conditionType)
            @case('field_expression')
                <x-data-lens::filter-inline.field-condition-summary :condition="$condition" :model="$model" />
                @break
            @case('relationship_expression')
                <x-data-lens::filter-inline.relationship-condition-summary :condition="$condition" :model="$model" />
                @break
            @case('aggregate_expression')
                <x-data-lens::filter-inline.aggregate-condition-summary :condition="$condition" :model="$model" />
                @break
            @default
                <div class="text-sm text-gray-500">Unknown condition type</div>
        @endswitch
    </div>

    {{-- Action Buttons --}}
    <div class="flex items-center gap-1 shrink-0">
        @if($editAction)
            {!! $editAction->toHtml() !!}
        @endif
        @if($deleteAction)
            {!! $deleteAction->toHtml() !!}
        @endif
    </div>
</div>
