{{-- Field picker. Search and tabs run in the browser; following a relationship asks the server for that model's fields. --}}
<div
    class="dlfb-picker"
    wire:key="dlfb-picker-{{ $editor['kind'] }}"
    x-data="{
        data: @js($editor),
        query: '',
        tab: 'all',
        browsing: null,
        loading: false,
        has: 'has',
        related: [],
        timer: null,
        matches(text) { return String(text).toLowerCase().includes(this.query.trim().toLowerCase()) },
        get fieldList() { return this.data.fields.filter((f) => ! f.custom && this.matches(f.label)) },
        get customList() { return this.data.fields.filter((f) => f.custom && this.matches(f.label)) },
        get relationshipList() { return this.data.relationships.filter((r) => this.matches(r.label)) },
        get searching() { return this.query.trim() !== '' },
        show(section) { return this.searching || this.tab === 'all' || this.tab === section },
        get nothingFound() {
            return this.searching && this.fieldList.length === 0 && this.customList.length === 0
                && this.relationshipList.length === 0 && this.related.length === 0
        },
        icon(type) { return this.data.icons[type] ?? this.data.icons.text },
        searchRelated() {
            clearTimeout(this.timer)
            const term = this.query.trim()
            if (! this.data.allowRelationships || term.length < 2) { this.related = []; return }
            this.timer = setTimeout(async () => { this.related = (await call('searchRelated', { term })) || [] }, 250)
        },
        async browse(segments) {
            this.loading = true
            const result = await call('relationshipOptions', { segments })
            this.browsing = Object.assign({ segments }, result || {})
            this.loading = false
            this.$nextTick(() => this.$refs.browseHeading?.focus())
        },
        back() {
            if (! this.browsing) { return }
            const segments = this.browsing.segments.slice(0, -1)
            if (segments.length) { this.browse(segments) } else { this.browsing = null; this.$nextTick(() => this.$refs.search?.focus()) }
        },
    }"
    x-init="$nextTick(() => $refs.search?.focus())"
>
    <div class="dlfb-editor__head">
        <div class="dlfb-editor__heading">
            <span class="dlfb-muted">{{ $editor['context'] }}</span>
            <h3 class="dlfb-title">{{ $editor['title'] }}</h3>
        </div>

        @if ($editor['canCancel'])
            <button type="button" class="dlfb-btn dlfb-btn--ghost" x-on:click="run('cancelPicker')">
                {{ __('data-lens::data-lens.filter_builder.picker.cancel') }}
            </button>
        @endif
    </div>

    {{-- Browsing a relationship --}}
    <template x-if="browsing">
        <div class="dlfb-stack">
            <button type="button" class="dlfb-btn dlfb-btn--ghost dlfb-btn--back" x-on:click="back()">
                ‹ <span x-text="browsing.segments.length > 1 ? @js(__('data-lens::data-lens.filter_builder.picker.back')) : @js(__('data-lens::data-lens.filter_builder.picker.all_fields'))"></span>
            </button>

            <h4 class="dlfb-subtitle" tabindex="-1" x-ref="browseHeading" x-text="browsing.label"></h4>

            <fieldset class="dlfb-fieldset">
                <legend class="dlfb-label">{{ __('data-lens::data-lens.filter_builder.picker.the_record_must') }}</legend>
                <div class="dlfb-choice__options dlfb-choice__options--cards">
                    <label class="dlfb-pill dlfb-pill--card">
                        <input type="radio" class="dlfb-pill__input" value="has" x-model="has" />
                        <span class="dlfb-pill__stack">
                            <span x-text="@js(__('data-lens::data-lens.filter_builder.picker.have_at_least_one', ['noun' => '__NOUN__'])).replace('__NOUN__', browsing.noun)"></span>
                            <span class="dlfb-muted">{{ __('data-lens::data-lens.filter_builder.picker.have_help') }}</span>
                        </span>
                    </label>
                    <label class="dlfb-pill dlfb-pill--card">
                        <input type="radio" class="dlfb-pill__input" value="doesnt_have" x-model="has" />
                        <span class="dlfb-pill__stack">
                            <span x-text="@js(__('data-lens::data-lens.filter_builder.picker.have_none', ['plural' => '__PLURAL__'])).replace('__PLURAL__', browsing.plural)"></span>
                            <span class="dlfb-muted">{{ __('data-lens::data-lens.filter_builder.picker.have_none_help') }}</span>
                        </span>
                    </label>
                </div>
            </fieldset>

            <span class="dlfb-section-title" x-text="@js(__('data-lens::data-lens.filter_builder.picker.where_the', ['noun' => '__NOUN__'])).replace('__NOUN__', browsing.noun)"></span>
            <div class="dlfb-grid">
                <template x-for="field in browsing.fields" :key="field.key">
                    <button type="button" class="dlfb-option" x-on:click="run('pickRelated', { segments: browsing.segments, conditionType: has, field: field.key })">
                        <span class="dlfb-option__icon" x-html="icon(field.type)"></span>
                        <span class="dlfb-option__label" x-text="field.label"></span>
                    </button>
                </template>
            </div>

            <template x-if="browsing.relationships.length">
                <div class="dlfb-stack dlfb-stack--tight">
                    <span class="dlfb-section-title" x-text="@js(__('data-lens::data-lens.filter_builder.picker.go_deeper', ['noun' => '__NOUN__'])).replace('__NOUN__', browsing.noun)"></span>
                    <div class="dlfb-grid">
                        <template x-for="relationship in browsing.relationships" :key="relationship.key">
                            <button type="button" class="dlfb-option" x-on:click="browse([...browsing.segments, relationship.key])">
                                <span class="dlfb-option__icon dlfb-option__icon--related" x-html="icon('relationship')"></span>
                                <span class="dlfb-option__label" x-text="relationship.label"></span>
                                <span class="dlfb-option__tag">›</span>
                            </button>
                        </template>
                    </div>
                </div>
            </template>

            <button
                type="button"
                class="dlfb-btn dlfb-btn--dashed"
                x-on:click="run('pickRelated', { segments: browsing.segments, conditionType: has, field: null })"
                x-text="has === 'has'
                    ? @js(__('data-lens::data-lens.filter_builder.picker.just_exists', ['article' => '__ARTICLE__', 'noun' => '__NOUN__'])).replace('__ARTICLE__', browsing.article).replace('__NOUN__', browsing.noun)
                    : @js(__('data-lens::data-lens.filter_builder.picker.just_none', ['plural' => '__PLURAL__'])).replace('__PLURAL__', browsing.plural)"
            ></button>
        </div>
    </template>

    {{-- Choosing a field or relationship --}}
    <div class="dlfb-stack" x-show="! browsing">
        <label class="dlfb-search">
            {!! \Padmission\DataLens\Filters\Builder\FilterOutlineView::typeIcon('search') !!}
            <span class="dlfb-sr">{{ $editor['allowRelationships'] ? __('data-lens::data-lens.filter_builder.picker.search') : __('data-lens::data-lens.filter_builder.picker.search_fields') }}</span>
            <input
                type="search"
                x-ref="search"
                x-model="query"
                x-on:input="searchRelated()"
                x-on:keydown.escape.stop="query ? (query = '') : (@js($editor['canCancel']) && run('cancelPicker'))"
                placeholder="{{ $editor['allowRelationships'] ? __('data-lens::data-lens.filter_builder.picker.search') : __('data-lens::data-lens.filter_builder.picker.search_fields') }}"
            />
        </label>

        @if ($editor['allowRelationships'])
            <div class="dlfb-tabs" role="tablist" x-show="! searching">
                @foreach (['all' => 'tab_all', 'fields' => 'tab_fields', 'custom' => 'tab_custom', 'related' => 'tab_related'] as $tabKey => $tabLabel)
                    @continue($tabKey === 'custom' && collect($editor['fields'])->where('custom', true)->isEmpty())
                    <button
                        type="button"
                        role="tab"
                        class="dlfb-tab"
                        x-bind:aria-selected="tab === '{{ $tabKey }}'"
                        x-on:click="tab = '{{ $tabKey }}'"
                    >{{ __('data-lens::data-lens.filter_builder.picker.' . $tabLabel) }}</button>
                @endforeach
            </div>
        @endif

        <template x-if="show('fields') && fieldList.length">
            <div class="dlfb-stack dlfb-stack--tight">
                <span class="dlfb-section-title">{{ __('data-lens::data-lens.filter_builder.picker.section_fields') }}</span>
                <div class="dlfb-grid">
                    <template x-for="field in fieldList" :key="field.key">
                        <button type="button" class="dlfb-option" x-on:click="run('pickField', { field: field.key })">
                            <span class="dlfb-option__icon" x-html="field.icon"></span>
                            <span class="dlfb-option__label" x-text="field.label"></span>
                        </button>
                    </template>
                </div>
            </div>
        </template>

        <template x-if="show('custom') && customList.length">
            <div class="dlfb-stack dlfb-stack--tight">
                <span class="dlfb-section-title">{{ __('data-lens::data-lens.filter_builder.picker.section_custom') }}</span>
                <div class="dlfb-grid">
                    <template x-for="field in customList" :key="field.key">
                        <button type="button" class="dlfb-option" x-on:click="run('pickField', { field: field.key })">
                            <span class="dlfb-option__icon" x-html="field.icon"></span>
                            <span class="dlfb-option__label" x-text="field.label"></span>
                        </button>
                    </template>
                </div>
            </div>
        </template>

        <template x-if="data.allowRelationships && show('related') && relationshipList.length">
            <div class="dlfb-stack dlfb-stack--tight">
                <span class="dlfb-section-title">{{ __('data-lens::data-lens.filter_builder.picker.section_related') }}</span>
                <div class="dlfb-grid">
                    <template x-for="relationship in relationshipList" :key="relationship.key">
                        <button type="button" class="dlfb-option" x-on:click="browse([relationship.key])">
                            <span class="dlfb-option__icon dlfb-option__icon--related" x-html="icon('relationship')"></span>
                            <span class="dlfb-option__label" x-text="relationship.label"></span>
                            <span class="dlfb-option__tag">{{ __('data-lens::data-lens.filter_builder.picker.related_tag') }} ›</span>
                        </button>
                    </template>
                </div>
            </div>
        </template>

        <template x-if="searching && related.length">
            <div class="dlfb-stack dlfb-stack--tight">
                <span class="dlfb-section-title">{{ __('data-lens::data-lens.filter_builder.picker.section_related_fields') }}</span>
                <div class="dlfb-grid">
                    <template x-for="field in related" :key="field.relationship + '.' + field.key">
                        <button type="button" class="dlfb-option" x-on:click="run('pickRelated', { segments: [field.relationship], conditionType: 'has', field: field.key })">
                            <span class="dlfb-option__icon dlfb-option__icon--related" x-html="icon(field.type)"></span>
                            <span class="dlfb-option__label"><span class="dlfb-muted" x-text="field.relationshipLabel + ' › '"></span><span x-text="field.label"></span></span>
                        </button>
                    </template>
                </div>
            </div>
        </template>

        @if ($editor['allowAggregate'])
            <template x-if="! searching && (tab === 'all' || tab === 'related')">
                <button type="button" class="dlfb-option dlfb-option--wide" x-on:click="run('pickAggregate')">
                    <span class="dlfb-option__icon dlfb-option__icon--related" x-html="icon('number')"></span>
                    <span class="dlfb-option__label dlfb-pill__stack">
                        <span>{{ __('data-lens::data-lens.filter_builder.picker.aggregate') }}</span>
                        <span class="dlfb-muted">{{ __('data-lens::data-lens.filter_builder.picker.aggregate_help') }}</span>
                    </span>
                </button>
            </template>
        @endif

        <p class="dlfb-muted" x-show="nothingFound" x-text="@js(__('data-lens::data-lens.filter_builder.picker.no_results', ['term' => '__TERM__'])).replace('__TERM__', query.trim())"></p>

        @if ($editor['allowRelationships'])
            <p class="dlfb-muted dlfb-hint" x-show="! searching">{{ __('data-lens::data-lens.filter_builder.picker.search_related_hint') }}</p>
        @endif
    </div>

    <div class="dlfb-muted" x-show="loading">{{ __('data-lens::data-lens.filter_builder.picker.loading') }}</div>
</div>
