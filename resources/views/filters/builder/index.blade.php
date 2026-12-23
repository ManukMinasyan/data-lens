@php
    $vm = $field->getViewModel();
    $editor = $vm['editor'];
    $key = $getKey();
    $countKey = md5(json_encode($getState()) . json_encode($vm['topLogic']));
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="dlfb"
        x-data="{
            key: @js($key),
            labels: @js(['and' => __('data-lens::data-lens.filter_builder.outline.and'), 'or' => __('data-lens::data-lens.filter_builder.outline.or')]),
            pending: null,
            seq: 0,
            call(method, args = {}) { return $wire.callSchemaComponentMethod(this.key, method, args) },
            {{-- Calls that change what the builder shows. The click is reflected at once (see is() and logic()); the server's render replaces it when it arrives. --}}
            run(method, args = {}) {
                const seq = ++this.seq
                this.pending = { method, ...args }
                return this.call(method, args).finally(() => { if (seq === this.seq) { this.pending = null } })
            },
            is(method, path = null) { return this.pending?.method === method && (path === null || this.pending.path === path) },
            logic(scope, current) {
                if (this.pending?.method === 'setTopLogic' && scope === 'top') { return this.pending.logic }
                if (this.pending?.method === 'setGroupLogic' && scope === 'g' + this.pending.group) { return this.pending.logic }
                return current
            },
        }"
        x-bind:class="{
            'dlfb--busy': pending !== null && ! ['setTopLogic', 'setGroupLogic'].includes(pending.method),
            'dlfb--selecting': is('select'),
        }"
    >
        @include('data-lens::filters.builder.partials.styles')

        <div class="dlfb-layout">
            {{-- Outline --}}
            <nav class="dlfb-outline" aria-label="{{ __('data-lens::data-lens.filter_builder.outline.label') }}">
                <div class="dlfb-outline__head">
                    @if ($vm['showTopLogic'])
                        <span>{{ __('data-lens::data-lens.filter_builder.outline.matching') }}</span>
                        <div class="dlfb-segmented" role="radiogroup" aria-label="{{ __('data-lens::data-lens.filter_builder.outline.matching') }}">
                            @foreach (['and' => 'all', 'or' => 'any'] as $logicValue => $logicLabel)
                                <button
                                    type="button"
                                    role="radio"
                                    aria-checked="{{ $vm['topLogic'] === $logicValue ? 'true' : 'false' }}"
                                    x-bind:aria-checked="logic('top', @js($vm['topLogic'])) === '{{ $logicValue }}' ? 'true' : 'false'"
                                    class="dlfb-segmented__option"
                                    x-on:click="run('setTopLogic', { logic: '{{ $logicValue }}' })"
                                >{{ __('data-lens::data-lens.filter_builder.outline.' . $logicLabel) }}</button>
                            @endforeach
                        </div>
                        <span>{{ __('data-lens::data-lens.filter_builder.outline.of') }}</span>
                    @else
                        <span class="dlfb-label">{{ __('data-lens::data-lens.filter_builder.outline.label') }}</span>
                    @endif
                </div>

                <div class="dlfb-outline__list">
                    @forelse ($vm['items'] as $item)
                        @if ($item['connector'] !== null)
                            @include('data-lens::filters.builder.partials.connector', ['logic' => $item['connector'], 'scope' => 'top'])
                        @endif

                        @if ($item['kind'] === 'set')
                            <div
                                class="dlfb-set {{ $item['selected'] ? 'dlfb-set--selected' : '' }}"
                                x-bind:class="{ 'dlfb-set--pending': is('select', '{{ $item['path'] }}'), 'dlfb-removing': is('remove', '{{ $item['path'] }}') }"
                                wire:key="dlfb-set-{{ $item['path'] }}"
                            >
                                <button
                                    type="button"
                                    class="dlfb-set__head"
                                    x-on:click="run('select', { path: '{{ $item['path'] }}' })"
                                    @if ($item['selected']) aria-current="true" @endif
                                >
                                    <span class="dlfb-badge {{ $item['selected'] ? 'dlfb-badge--on' : '' }}">{{ $item['number'] }}</span>
                                    <span class="dlfb-set__title">{{ $item['title'] }}</span>
                                    <span class="dlfb-muted">{{ __('data-lens::data-lens.filter_builder.outline.edit_set') }}</span>
                                </button>

                                @forelse ($item['members'] as $member)
                                    @if ($member['connector'] !== null)
                                        @include('data-lens::filters.builder.partials.connector', ['logic' => $member['connector'], 'scope' => $item['path']])
                                    @endif
                                    @include('data-lens::filters.builder.partials.outline-item', ['item' => $member, 'inSet' => true])
                                @empty
                                    <span class="dlfb-muted dlfb-set__empty">{{ __('data-lens::data-lens.filter_builder.outline.empty_set') }}</span>
                                @endforelse

                                <button type="button" class="dlfb-link dlfb-link--small" x-on:click="run('openPicker', { kind: 'group', path: '{{ $item['path'] }}' })">
                                    + {{ __('data-lens::data-lens.filter_builder.outline.add_to_set') }}
                                </button>
                            </div>
                        @else
                            @include('data-lens::filters.builder.partials.outline-item', ['item' => $item, 'inSet' => false])
                        @endif
                    @empty
                        <p class="dlfb-empty">{{ __('data-lens::data-lens.filter_builder.outline.empty_help') }}</p>
                    @endforelse
                </div>

                <div class="dlfb-outline__foot">
                    <button type="button" class="dlfb-btn" x-on:click="run('openPicker', { kind: 'top' })">
                        + {{ __('data-lens::data-lens.filter_builder.outline.add_condition') }}
                    </button>
                    <button type="button" class="dlfb-btn dlfb-btn--ghost" x-on:click="run('addSet')">
                        {{ __('data-lens::data-lens.filter_builder.outline.add_set') }}
                    </button>
                </div>
            </nav>

            {{-- Editor --}}
            <section class="dlfb-editor" aria-live="polite">
                @include('data-lens::filters.builder.partials.editor', ['editor' => $editor, 'childSchema' => $getChildSchema()])
            </section>
        </div>

        {{-- Status --}}
        <div class="dlfb-status" wire:key="dlfb-status-{{ $countKey }}">
            @if ($vm['blockingCount'] > 0)
                <span class="dlfb-status__issue">
                    {{ trans_choice('data-lens::data-lens.filter_builder.outline.blocking', $vm['blockingCount'], ['count' => $vm['blockingCount']]) }}
                </span>
            @endif

            @if ($vm['canCount'] && $vm['hasConditions'])
                <div
                    class="dlfb-row"
                    x-data="{
                        state: 'idle',
                        text: '',
                        async run() {
                            this.state = 'counting'
                            const result = await call('countMatchingRecords')
                            if (result && result.message) {
                                this.state = 'done'
                                this.text = result.message
                            } else {
                                this.state = 'error'
                                this.text = (result && result.error) || @js(__('data-lens::data-lens.filter_builder.count.failed'))
                            }
                        },
                    }"
                    role="status"
                >
                    <span class="dlfb-dot" x-bind:class="{ 'dlfb-dot--ok': state === 'done', 'dlfb-dot--busy': state === 'counting', 'dlfb-dot--error': state === 'error' }"></span>
                    <span x-show="state === 'counting'">{{ __('data-lens::data-lens.filter_builder.count.counting') }}</span>
                    <span x-show="state === 'done' || state === 'error'" x-text="text"></span>
                    <button
                        type="button"
                        class="dlfb-link"
                        x-on:click="run()"
                        x-bind:disabled="state === 'counting'"
                        x-text="state === 'idle' ? @js(__('data-lens::data-lens.filter_builder.count.button')) : @js(__('data-lens::data-lens.filter_builder.count.recount'))"
                    ></button>
                </div>
            @endif
        </div>
    </div>
</x-dynamic-component>
