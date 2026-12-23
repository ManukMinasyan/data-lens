@props(['statePath', 'index'])

@php
    use Filament\Support\Facades\FilamentView;
@endphp

<div
    {{ $attributes->merge(['class' => 'rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 shadow-sm']) }}
    x-data="{
        collapsed: @entangle($statePath . '.' . $index . '.collapsed').live
    }"
>
    {{-- Header --}}
    <div class="flex items-center justify-between p-4 border-b border-gray-200 dark:border-gray-700">
        <div class="flex items-center gap-3 flex-1">
            {{-- Drag handle --}}
            <div class="cursor-move text-gray-400 hover:text-gray-600 dark:hover:text-gray-300">
                <x-filament::icon icon="heroicon-o-bars-3" class="w-5 h-5" />
            </div>

            {{-- Group info --}}
            <div class="flex-1">
                <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">
                    {{ __('data-lens::data-lens.filters.filter_group') }} #{{ $index + 1 }}
                </h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    <span x-text="$wire.{{ $statePath }}.{{ $index }}.data?.expressions?.length || 0"></span>
                    {{ __('data-lens::data-lens.filters.conditions') }}
                </p>
            </div>

            {{-- Logic Operator Badge (clickable) --}}
            <div class="mr-2">
                <button
                    type="button"
                    @click="$wire.{{ $statePath }}.{{ $index }}.data.logic_operator = $wire.{{ $statePath }}.{{ $index }}.data.logic_operator === 'and' ? 'or' : 'and'"
                    class="inline-flex items-center px-2.5 py-1 rounded-md text-xs font-medium transition-colors cursor-pointer hover:opacity-80"
                    x-bind:class="{
                        'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400': $wire.{{ $statePath }}.{{ $index }}.data?.logic_operator === 'and',
                        'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-400': $wire.{{ $statePath }}.{{ $index }}.data?.logic_operator === 'or'
                    }"
                    x-bind:title="$wire.{{ $statePath }}.{{ $index }}.data?.logic_operator === 'and' ? 'Click to match ANY condition' : 'Click to match ALL conditions'"
                >
                    <span x-text="$wire.{{ $statePath }}.{{ $index }}.data?.logic_operator === 'and' ? 'Match ALL' : 'Match ANY'"></span>
                </button>
            </div>
        </div>

        {{-- Actions --}}
        <div class="flex items-center gap-2">
            {{-- Collapse toggle --}}
            <button
                type="button"
                @click="collapsed = !collapsed"
                class="p-1.5 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 transition"
            >
                <x-filament::icon
                    icon="heroicon-o-chevron-down"
                    class="w-4 h-4 text-gray-500 transition-transform"
                    x-bind:class="{ 'rotate-180': collapsed }"
                />
            </button>
        </div>
    </div>

    {{-- Content --}}
    <div x-show="!collapsed" x-collapse>
        {{ $slot }}
    </div>
</div>
