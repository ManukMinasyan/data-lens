{{-- One condition in the outline: a plain field condition, an aggregate, or a related-records condition with its own conditions listed beneath it. --}}
@php
    $issueClass = $item['issue'] === null ? '' : ($item['issueLevel'] === 'error' ? 'dlfb-card--blocking' : 'dlfb-card--warning');
@endphp

<div class="dlfb-item" x-bind:class="{ 'dlfb-removing': is('remove', '{{ $item['path'] }}') }" wire:key="dlfb-item-{{ $item['path'] }}">
    <button
        type="button"
        class="dlfb-card {{ $item['selected'] ? 'dlfb-card--selected' : '' }} {{ $issueClass }} {{ $inSet ? 'dlfb-card--member' : '' }}"
        x-bind:class="{ 'dlfb-card--pending': is('select', '{{ $item['path'] }}') }"
        x-on:click="run('select', { path: '{{ $item['path'] }}' })"
        @if ($item['selected']) aria-current="true" @endif
    >
        @if (! $inSet && $item['number'] !== null)
            <span class="dlfb-badge {{ $item['selected'] ? 'dlfb-badge--on' : '' }}">{{ $item['number'] }}</span>
        @endif

        <span class="dlfb-card__body">
            @include('data-lens::filters.builder.partials.segments', ['segments' => $item['segments']])

            @if ($item['issue'] !== null)
                <span class="dlfb-issue {{ $item['issueLevel'] === 'error' ? 'dlfb-issue--blocking' : '' }}">{{ $item['issue'] }}</span>
            @elseif ($item['hasSubIssue'])
                <span class="dlfb-issue">{{ __('data-lens::data-lens.filter_builder.issues.sub_needs_attention') }}</span>
            @endif
        </span>
    </button>

    @if ($item['type'] === 'relationship_expression' && $item['subs'] !== [])
        <div class="dlfb-subs">
            @foreach ($item['subs'] as $sub)
                <button
                    type="button"
                    wire:key="dlfb-sub-{{ $sub['path'] }}"
                    class="dlfb-sub {{ $sub['selected'] ? 'dlfb-sub--selected' : '' }} {{ $sub['issue'] === null ? '' : ($sub['issueLevel'] === 'error' ? 'dlfb-sub--blocking' : 'dlfb-sub--warning') }}"
                    x-bind:class="{ 'dlfb-sub--pending': is('select', '{{ $sub['path'] }}'), 'dlfb-removing': is('remove', '{{ $sub['path'] }}') }"
                    x-on:click="run('select', { path: '{{ $sub['path'] }}' })"
                    @if ($sub['selected']) aria-current="true" @endif
                >
                    <span class="dlfb-sub__conn">{{ $sub['connector'] }}</span>
                    <span class="dlfb-card__body">
                        @include('data-lens::filters.builder.partials.segments', ['segments' => $sub['segments']])
                        @if ($sub['issue'] !== null)
                            <span class="dlfb-issue {{ $sub['issueLevel'] === 'error' ? 'dlfb-issue--blocking' : '' }}">{{ $sub['issue'] }}</span>
                        @elseif ($sub['notApplied'])
                            <span class="dlfb-issue">{{ __('data-lens::data-lens.filter_builder.editor.not_applied_short') }}</span>
                        @endif
                    </span>
                </button>
            @endforeach

            <button type="button" class="dlfb-link dlfb-link--small" x-on:click="run('openPicker', { kind: 'related', path: '{{ $item['path'] }}' })">
                + {{ __('data-lens::data-lens.filter_builder.outline.add_sub', ['noun' => $item['noun']]) }}
            </button>
        </div>
    @endif
</div>
