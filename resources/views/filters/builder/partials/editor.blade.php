{{-- Right-hand pane: the picker, or the editor for the selected item. --}}
@if ($editor['mode'] === 'pick')
    @include('data-lens::filters.builder.partials.picker', ['editor' => $editor])
@elseif ($editor['mode'] === 'none')
    <div class="dlfb-empty-editor">
        <p class="dlfb-title">{{ __('data-lens::data-lens.filter_builder.editor.none_title') }}</p>
        <p class="dlfb-muted">{{ __('data-lens::data-lens.filter_builder.editor.none_help') }}</p>
        <div class="dlfb-row">
            <button type="button" class="dlfb-btn dlfb-btn--primary" x-on:click="run('openPicker', { kind: 'top' })">
                + {{ __('data-lens::data-lens.filter_builder.outline.add_condition') }}
            </button>
        </div>
    </div>
@elseif ($editor['mode'] === 'set')
    <div class="dlfb-stack dlfb-stack--loose" wire:key="dlfb-editor-{{ $editor['path'] }}">
        <div class="dlfb-editor__head">
            <span class="dlfb-muted">{{ $editor['context'] }}</span>
            <div class="dlfb-row">
                <button type="button" class="dlfb-btn dlfb-btn--ghost dlfb-btn--danger" x-on:click="run('remove', { path: '{{ $editor['path'] }}' })">
                    {{ __('data-lens::data-lens.filter_builder.editor.delete_set') }}
                </button>
            </div>
        </div>

        <div class="dlfb-row dlfb-row--baseline dlfb-lead">
            <span>{{ __('data-lens::data-lens.filter_builder.editor.match') }}</span>
            <div class="dlfb-segmented" role="radiogroup" aria-label="{{ __('data-lens::data-lens.filter_builder.editor.match') }}">
                @foreach (['or' => 'any', 'and' => 'all'] as $logicValue => $logicLabel)
                    <button
                        type="button"
                        role="radio"
                        aria-checked="{{ $editor['logic'] === $logicValue ? 'true' : 'false' }}"
                        x-bind:aria-checked="logic('g{{ $editor['group'] }}', @js($editor['logic'])) === '{{ $logicValue }}' ? 'true' : 'false'"
                        class="dlfb-segmented__option"
                        x-on:click="run('setGroupLogic', { group: {{ $editor['group'] }}, logic: '{{ $logicValue }}' })"
                    >{{ __('data-lens::data-lens.filter_builder.outline.' . $logicLabel) }}</button>
                @endforeach
            </div>
            <span>{{ __('data-lens::data-lens.filter_builder.editor.of_these') }}</span>
        </div>

        <div class="dlfb-stack dlfb-stack--tight">
            @forelse ($editor['members'] as $member)
                <button
                    type="button"
                    class="dlfb-row-card {{ $member['issue'] === null ? '' : ($member['issueLevel'] === 'error' ? 'dlfb-card--blocking' : 'dlfb-card--warning') }}"
                    x-bind:class="{ 'dlfb-row-card--pending': is('select', '{{ $member['path'] }}') }"
                    x-on:click="run('select', { path: '{{ $member['path'] }}' })"
                >
                    <span class="dlfb-sub__conn">
                        @if ($member['connector'] !== null)
                            <span x-text="labels[logic('g{{ $editor['group'] }}', @js($member['connector']))]">{{ __('data-lens::data-lens.filter_builder.outline.' . $member['connector']) }}</span>
                        @endif
                    </span>
                    <span class="dlfb-card__body">
                        @include('data-lens::filters.builder.partials.segments', ['segments' => $member['segments']])
                        @if ($member['issue'] !== null)
                            <span class="dlfb-issue {{ $member['issueLevel'] === 'error' ? 'dlfb-issue--blocking' : '' }}">{{ $member['issue'] }}</span>
                        @endif
                    </span>
                    <span class="dlfb-muted" aria-hidden="true">›</span>
                </button>
            @empty
                <p class="dlfb-muted">{{ __('data-lens::data-lens.filter_builder.editor.empty_set') }}</p>
            @endforelse

            <div class="dlfb-row">
                <button type="button" class="dlfb-btn" x-on:click="run('openPicker', { kind: 'group', path: '{{ $editor['path'] }}' })">
                    + {{ __('data-lens::data-lens.filter_builder.outline.add_to_set') }}
                </button>
            </div>
        </div>

        @if (count($editor['members']) > 0)
            <div class="dlfb-stack dlfb-stack--tight dlfb-divider">
                <div class="dlfb-row">
                    <button type="button" class="dlfb-btn dlfb-btn--ghost" x-on:click="run('ungroup', { group: {{ $editor['group'] }} })">
                        {{ __('data-lens::data-lens.filter_builder.editor.ungroup') }}
                    </button>
                </div>
                <span class="dlfb-muted">{{ $editor['ungroupNote'] }}</span>
            </div>
        @endif

        <div class="dlfb-reads">
            <span class="dlfb-section-title">{{ __('data-lens::data-lens.filter_builder.editor.reads_as') }}</span>
            <span>{{ $editor['sentence'] }}</span>
        </div>
    </div>
@else
    {{-- field, relationship and aggregate conditions, and conditions on a related record --}}
    <div class="dlfb-stack dlfb-stack--loose" wire:key="dlfb-editor-{{ $editor['path'] }}">
        <div class="dlfb-editor__head">
            <div class="dlfb-row dlfb-row--wrap">
                @if ($editor['back'] ?? null)
                    <button type="button" class="dlfb-btn dlfb-btn--ghost dlfb-btn--back" x-on:click="run('select', { path: '{{ $editor['back']['path'] }}' })">
                        ‹ {{ $editor['back']['label'] }}
                    </button>
                @endif
                <span class="dlfb-muted">{{ $editor['context'] }}</span>
            </div>

            <div class="dlfb-row dlfb-row--wrap">
                @if (! ($editor['isSub'] ?? false))
                    <button type="button" class="dlfb-btn dlfb-btn--ghost" x-on:click="run('addAlternative', { path: '{{ $editor['path'] }}' })">
                        {{ $editor['alternativeLabel'] }}
                    </button>
                @endif
                <button type="button" class="dlfb-btn dlfb-btn--ghost" x-on:click="run('duplicate', { path: '{{ $editor['path'] }}' })">
                    {{ __('data-lens::data-lens.filter_builder.editor.duplicate') }}
                </button>
                <button type="button" class="dlfb-btn dlfb-btn--ghost dlfb-btn--danger" x-on:click="run('remove', { path: '{{ $editor['path'] }}' })">
                    {{ __('data-lens::data-lens.filter_builder.editor.delete') }}
                </button>
            </div>
        </div>

        <div class="dlfb-row dlfb-row--wrap dlfb-row--baseline">
            <h3 class="dlfb-title">{{ $editor['title'] ?? '' }}</h3>
            @if (filled($editor['typeLabel'] ?? null))
                <span class="dlfb-tag">{{ $editor['typeLabel'] }}</span>
            @endif
            @if ($editor['custom'] ?? false)
                <span class="dlfb-tag">{{ __('data-lens::data-lens.filter_builder.editor.custom_field') }}</span>
            @endif
            @if ($editor['mode'] === 'field')
                <button type="button" class="dlfb-link" x-on:click="run('openPicker', { kind: 'replace', path: '{{ $editor['path'] }}' })">
                    {{ __('data-lens::data-lens.filter_builder.editor.change_field') }}
                </button>
            @endif
        </div>

        @if ($editor['issue'] !== null && ! $editor['blocking'])
            <p class="dlfb-note">{{ __('data-lens::data-lens.filter_builder.editor.saved_before') }}</p>
        @endif

        @if ($editor['notApplied'] ?? false)
            <p class="dlfb-note">{{ __('data-lens::data-lens.filter_builder.editor.not_applied') }}</p>
        @endif

        <div class="dlfb-schema">
            {{ $childSchema }}
        </div>

        @if ($editor['mode'] === 'relationship')
            <div class="dlfb-stack dlfb-stack--tight dlfb-divider">
                <span class="dlfb-label">{{ __('data-lens::data-lens.filter_builder.editor.subs_title', ['noun' => $editor['noun']]) }}</span>
                <span class="dlfb-muted">{{ $editor['subsHelp'] }}</span>

                @foreach ($editor['subs'] as $sub)
                    <button
                        type="button"
                        wire:key="dlfb-editor-sub-{{ $sub['path'] }}"
                        class="dlfb-row-card {{ $sub['issue'] === null ? '' : ($sub['issueLevel'] === 'error' ? 'dlfb-card--blocking' : 'dlfb-card--warning') }}"
                        x-bind:class="{ 'dlfb-row-card--pending': is('select', '{{ $sub['path'] }}') }"
                        x-on:click="run('select', { path: '{{ $sub['path'] }}' })"
                    >
                        <span class="dlfb-sub__conn">{{ $sub['connector'] }}</span>
                        <span class="dlfb-card__body">
                            @include('data-lens::filters.builder.partials.segments', ['segments' => $sub['segments']])
                            @if ($sub['issue'] !== null)
                                <span class="dlfb-issue {{ $sub['issueLevel'] === 'error' ? 'dlfb-issue--blocking' : '' }}">{{ $sub['issue'] }}</span>
                            @endif
                        </span>
                        <span class="dlfb-muted" aria-hidden="true">›</span>
                    </button>
                @endforeach

                @if ($editor['canAddSub'])
                    <div class="dlfb-row">
                        <button type="button" class="dlfb-btn" x-on:click="run('openPicker', { kind: 'related', path: '{{ $editor['path'] }}' })">
                            + {{ __('data-lens::data-lens.filter_builder.outline.add_sub', ['noun' => $editor['noun']]) }}
                        </button>
                    </div>
                @endif
            </div>
        @endif

        <div class="dlfb-reads">
            <span class="dlfb-section-title">{{ __('data-lens::data-lens.filter_builder.editor.reads_as') }}</span>
            <span>{{ $editor['sentence'] }}</span>
        </div>
    </div>
@endif
