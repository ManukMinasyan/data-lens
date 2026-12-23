@php
    $statePath = $getStatePath();
    $conditions = $getState() ?? [];

    // Debug: Uncomment to see what data is available
    // dd([
    //     'statePath' => $statePath,
    //     'state' => $getState(),
    //     'conditions' => $conditions,
    // ]);
@endphp

<div class="space-y-2">
    @forelse($conditions as $index => $condition)
        <x-data-lens::filter-inline.condition-card
            :condition="$condition"
            :index="$index"
            :state-path="$statePath"
            wire:key="condition-{{ $statePath }}-{{ $index }}"
        />
    @empty
        <div class="flex items-center justify-center py-8 text-center border-2 border-dashed rounded-lg border-gray-300 dark:border-gray-700">
            <div class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('data-lens::data-lens.filters.no_conditions_in_group') }}
            </div>
        </div>
    @endforelse
</div>
