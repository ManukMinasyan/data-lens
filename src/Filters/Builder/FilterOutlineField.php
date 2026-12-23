<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Exceptions\MissingTenantException;
use Padmission\DataLens\Filters\Allowlist\FilterConditionValidator;
use Padmission\DataLens\Filters\Allowlist\FilterLimits;
use Padmission\DataLens\Filters\Builder\Components\EditorSchema;
use Padmission\DataLens\Filters\Table\Strategies\Aggregate\AggregateExpressionBuilder;
use Padmission\DataLens\Filters\Table\TableFilterBuilder;
use Padmission\DataLens\Filters\TableRepeater\DataTransformer;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\TenantColumnInspector;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Throwable;

/**
 * The outline filter builder: a list of plain-English conditions on the left
 * and an editor for the selected one on the right.
 *
 * State is the same `filters` list the classic repeater reads and writes, and
 * it's prepared for storage with the same DataTransformer, so reports saved
 * from either builder are identical to the query engine.
 */
class FilterOutlineField extends Field
{
    public const string UI_STATE_PATH = 'data_lens_filter_builder';

    public const string GLOBAL_LOGIC_PATH = 'settings.filters.global_logic_operator';

    /**
     * Marks a condition on related records that is stored only in
     * `value_array`. The query engine reads `value`, so such a condition is
     * skipped today; saving (with either builder) moves the list into
     * `value` and it starts applying. Never stored.
     */
    public const string NOT_APPLIED_FLAG = '__data_lens_not_applied';

    protected string $view = 'data-lens::filters.builder.index';

    protected string | Closure | null $modelClass = null;

    protected bool | Closure $canCountMatches = true;

    protected FilterAllowlist | Closure | null $allowlist = null;

    protected function setUp(): void
    {
        parent::setUp();

        FieldCatalog::flush();

        $this->default([]);

        $this->afterStateHydrated(function (FilterOutlineField $component, mixed $state): void {
            $groups = $component->normalizeForEditing($state);
            $component->state($groups);
            $component->rememberOriginal($groups);
        });

        $this->dehydrateStateUsing(fn (mixed $state): array => $this->prepareForStorage($state));

        // A live input in the editor pane changed: the outline's sentence for
        // that condition changes with it, and nothing outside this field does.
        $this->afterStateUpdated(fn (FilterOutlineField $component) => $component->partiallyRender());

        $this->schema(fn (): array => $this->getEditorComponents());

        $this->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            $count = count($this->getBlockingIssues());

            if ($count > 0) {
                $fail(trans_choice('data-lens::data-lens.filter_builder.issues.blocking', $count, ['count' => $count]));
            }
        });
    }

    public function modelClass(string | Closure | null $model): static
    {
        $this->modelClass = $model;

        return $this;
    }

    /**
     * Limits the builder to what the allowlist lists, for builders exposed
     * outside the report designer. The picker, search, editor options and
     * counting offer only listed fields and relationships, every action
     * refuses anything else, and no action can take the conditions past the
     * allowlist's limits. Conditions that break it are flagged on the outline
     * and block saving, but stay visible so they can be fixed or removed.
     *
     * Still validate what's submitted with FilterConditionValidator before
     * querying: form state comes from the browser.
     */
    public function allowlist(FilterAllowlist | Closure | null $allowlist): static
    {
        $this->allowlist = $allowlist;

        return $this;
    }

    public function getAllowlist(): ?FilterAllowlist
    {
        $allowlist = $this->evaluate($this->allowlist);

        return $allowlist instanceof FilterAllowlist ? $allowlist : null;
    }

    public function countMatches(bool | Closure $condition = true): static
    {
        $this->canCountMatches = $condition;

        return $this;
    }

    public function canCountMatches(): bool
    {
        return (bool) $this->evaluate($this->canCountMatches);
    }

    public function getModelClass(): ?string
    {
        $allowlist = $this->getAllowlist();

        if ($allowlist instanceof FilterAllowlist) {
            return $allowlist->model();
        }

        $model = $this->evaluate($this->modelClass);

        if (blank($model)) {
            $get = $this->makeGetUtility();
            $model = $get('data_model') ?? $get('../data_model') ?? $get('../../data_model');
        }

        return is_string($model) && $model !== '' && class_exists($model) ? $model : null;
    }

    // ------------------------------------------------------------------
    // State in and out
    // ------------------------------------------------------------------

    /**
     * @return array<string, array<string, mixed>> Groups keyed by id
     */
    public function normalizeForEditing(mixed $state): array
    {
        if (! $this->getAllowlist() instanceof FilterAllowlist) {
            return $this->normalizeStateForEditing($state);
        }

        // Allowlisted state may come from a URL or session the person can
        // edit. A shape the normalizer can't read starts the builder empty.
        try {
            return $this->normalizeStateForEditing($state);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function normalizeStateForEditing(mixed $state): array
    {
        // Same preparation the classic builder's edit modal relies on: list
        // values split into value_array and the select proxy pre-filled, so
        // inputs can show values their own hydration hooks can't reach.
        $groups = DataTransformer::transformForForm($this->flagConditionsNotApplied(is_iterable($state) ? $state : []));
        $tree = FilterTree::from($groups, FilterTree::OR);
        $model = $this->getModelClass();

        foreach ($tree->groups as $i => $group) {
            foreach ($tree->expressions($i) as $j => $expression) {
                $tree->groups[$i]['data']['expressions'][$j] = $this->normalizeExpression($expression, $model);

                if (($expression['type'] ?? null) === 'relationship_expression') {
                    $relatedModel = FilterSentence::relatedModel($expression['data'] ?? [], $model);

                    foreach ($tree->groups[$i]['data']['expressions'][$j]['data']['fields'] ?? [] as $k => $field) {
                        $tree->groups[$i]['data']['expressions'][$j]['data']['fields'][$k] = $this->normalizeExpression($field, $relatedModel, assignId: false);
                    }
                }
            }
        }

        return $tree->keyed();
    }

    /**
     * @param  iterable<mixed>  $state
     * @return array<int|string, mixed>
     */
    private function flagConditionsNotApplied(iterable $state): array
    {
        $groups = [];

        foreach ($state as $key => $group) {
            if (is_object($group) && method_exists($group, 'toArray')) {
                $group = $group->toArray();
            }

            if (is_array($group) && is_array($group['data']['expressions'] ?? null)) {
                foreach ($group['data']['expressions'] as $j => $expression) {
                    if (is_object($expression) && method_exists($expression, 'toArray')) {
                        $expression = $expression->toArray();
                        $group['data']['expressions'][$j] = $expression;
                    }

                    foreach ($expression['data']['fields'] ?? [] as $k => $field) {
                        $value = $field['data']['value'] ?? null;
                        $list = $field['data']['value_array'] ?? null;

                        if (is_array($field) && in_array($value, [null, '', []], true) && is_array($list) && $list !== []) {
                            $group['data']['expressions'][$j]['data']['fields'][$k]['data'][self::NOT_APPLIED_FLAG] = true;
                        }
                    }
                }
            }

            $groups[$key] = $group;
        }

        return $groups;
    }

    /**
     * The date strategy reads legacy `date_value*` keys before `value*`. The
     * value inputs only know `value*`, so move a legacy value across before
     * the condition can be opened. What the query does is unchanged.
     *
     * @param  array<string, mixed>  $expression
     * @return array<string, mixed>
     */
    private function normalizeExpression(array $expression, ?string $model, bool $assignId = true): array
    {
        if (($expression['type'] ?? null) !== 'field_expression' || ! is_array($expression['data'] ?? null)) {
            return $expression;
        }

        $data = $expression['data'];

        if (FieldCatalog::type($data['field'] ?? null, $model) === 'date') {
            foreach (ConditionEditor::LEGACY_DATE_KEYS as $legacyKey => $key) {
                if (filled($data[$legacyKey] ?? null)) {
                    $data[$key] = $data[$legacyKey];
                    $data[$legacyKey] = null;
                }
            }
        }

        $expression['data'] = $data;

        // Top-level conditions are tracked by id to tell changed ones apart.
        // Conditions on related records are stored without one.
        if ($assignId) {
            $expression['id'] ??= (string) Str::uuid();
        }

        return $expression;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function prepareForStorage(mixed $state): array
    {
        $tree = FilterTree::from(is_array($state) ? $state : [], FilterTree::OR);
        $model = $this->getModelClass();

        foreach ($tree->groups as $i => $group) {
            foreach ($tree->expressions($i) as $j => $expression) {
                $tree->groups[$i]['data']['expressions'][$j] = $this->stripFormKeys($expression, $model);

                if (($expression['type'] ?? null) === 'relationship_expression') {
                    $relatedModel = FilterSentence::relatedModel($expression['data'] ?? [], $model);

                    foreach ($tree->groups[$i]['data']['expressions'][$j]['data']['fields'] ?? [] as $k => $field) {
                        $tree->groups[$i]['data']['expressions'][$j]['data']['fields'][$k] = $this->stripFormKeys($field, $relatedModel);
                    }
                }
            }
        }

        return DataTransformer::transformForDatabase($tree->groups);
    }

    /**
     * @param  array<string, mixed>  $expression
     * @return array<string, mixed>
     */
    private function stripFormKeys(array $expression, ?string $model): array
    {
        if (! is_array($expression['data'] ?? null)) {
            return $expression;
        }

        foreach ([...ConditionEditor::PROXY_KEYS, self::NOT_APPLIED_FLAG] as $key) {
            unset($expression['data'][$key]);
        }

        if (($expression['type'] ?? null) !== 'field_expression') {
            return $expression;
        }

        // Legacy date keys were moved into value* when loaded, and the date
        // inputs mirror value* into them while editing; value* is the truth.
        if (FieldCatalog::type($expression['data']['field'] ?? null, $model) === 'date') {
            foreach (array_keys(ConditionEditor::LEGACY_DATE_KEYS) as $legacyKey) {
                if (array_key_exists($legacyKey, $expression['data'])) {
                    $expression['data'][$legacyKey] = null;
                }
            }
        }

        return $expression;
    }

    public function getTree(): FilterTree
    {
        $get = $this->makeGetUtility();

        return FilterTree::from(
            is_array($this->getState()) ? $this->getState() : [],
            $get(self::GLOBAL_LOGIC_PATH),
        );
    }

    private function commit(FilterTree $tree): bool
    {
        $refusal = $this->limitRefusal($tree);

        if ($refusal !== null) {
            Notification::make()->warning()->title($refusal)->send();

            return false;
        }

        $this->state($tree->keyed());
        $this->makeSetUtility()(self::GLOBAL_LOGIC_PATH, $tree->globalLogic);

        return true;
    }

    /**
     * Why a change can't be kept: it would add a group or condition past the
     * allowlist's limits. A change that removes things is always kept, so a
     * draft that's already over can still be trimmed.
     */
    private function limitRefusal(FilterTree $next): ?string
    {
        $limits = $this->getAllowlist()?->limits();

        if (! $limits instanceof FilterLimits) {
            return null;
        }

        $current = $this->getTree();

        if (count($next->groups) > $limits->groups && count($next->groups) > count($current->groups)) {
            return __('data-lens::data-lens.filter_builder.allowlist.too_many_groups', ['max' => $limits->groups]);
        }

        if ($next->totalConditions() > $limits->conditions && $next->totalConditions() > $current->totalConditions()) {
            return __('data-lens::data-lens.filter_builder.allowlist.too_many_conditions', ['max' => $limits->conditions]);
        }

        return null;
    }

    // ------------------------------------------------------------------
    // UI state (selection and picker), kept in a non-saved sibling field
    // ------------------------------------------------------------------

    /**
     * @return array{selected: ?string, mode: ?string, target: ?array<string, mixed>, original: array<string, string>}
     */
    public function getUi(): array
    {
        $ui = $this->makeGetUtility()(self::UI_STATE_PATH);
        $ui = is_array($ui) ? $ui : [];

        $ui = [
            'selected' => is_string($ui['selected'] ?? null) ? $ui['selected'] : null,
            'mode' => in_array($ui['mode'] ?? null, ['edit', 'pick'], true) ? $ui['mode'] : null,
            'target' => is_array($ui['target'] ?? null) ? $ui['target'] : null,
            'original' => is_array($ui['original'] ?? null) ? array_filter($ui['original'], is_string(...)) : [],
        ];

        if (! $this->getAllowlist() instanceof FilterAllowlist) {
            return $ui;
        }

        // The UI state is a form field the browser can set, so with an
        // allowlist a selection or picker target must point at a real node.
        $tree = $this->getTree();

        if ($ui['selected'] !== null && ! $tree->exists($ui['selected'])) {
            $ui['selected'] = null;
            $ui['mode'] = $ui['mode'] === 'edit' ? null : $ui['mode'];
        }

        if ($ui['target'] !== null && ! $this->isValidTarget($ui['target'], $tree)) {
            $ui['target'] = null;
            $ui['mode'] = $ui['mode'] === 'pick' ? null : $ui['mode'];
        }

        return $ui;
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function isValidTarget(array $target, FilterTree $tree): bool
    {
        if (isset($target['restoreLogic']) && ! in_array($target['restoreLogic'], [FilterTree::AND, FilterTree::OR], true)) {
            return false;
        }

        $path = is_string($target['path'] ?? null) ? $target['path'] : null;

        return match ($target['kind'] ?? null) {
            'top' => true,
            'group' => is_int($target['group'] ?? null) && isset($tree->groups[$target['group']]),
            'related' => ($tree->get($path)['type'] ?? null) === 'relationship_expression' && FilterTree::parsePath($path)['field'] === null,
            'replace' => ($tree->get($path)['type'] ?? null) === 'field_expression',
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function updateUi(array $changes): void
    {
        $this->makeSetUtility()(self::UI_STATE_PATH, array_merge($this->getUi(), $changes));
        $this->refreshEditor();
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    public function rememberOriginal(array $groups): void
    {
        $original = [];
        $tree = new FilterTree($groups);

        foreach ($tree->groups as $i => $group) {
            foreach ($tree->expressions($i) as $expression) {
                if (filled($expression['id'] ?? null)) {
                    $original[$expression['id']] = FilterIssues::fingerprint($expression);
                }
            }
        }

        $this->makeSetUtility()(self::UI_STATE_PATH, [
            'selected' => null,
            'mode' => $tree->groups === [] ? 'pick' : null,
            'target' => $tree->groups === [] ? ['kind' => 'top'] : null,
            'original' => $original,
        ]);
    }

    private function refreshEditor(): void
    {
        $this->clearCachedChildSchemas();

        try {
            foreach ($this->getChildSchemas(withHidden: true) as $schema) {
                // Inputs bind to their keys with entangle, so every key the
                // pane uses must exist. Missing and null mean the same thing
                // to the query engine.
                $schema->fillStateWithNull();
                $schema->callAfterStateHydrated();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ------------------------------------------------------------------
    // Editor pane
    // ------------------------------------------------------------------

    protected function makeChildSchema(string $key): Schema
    {
        // The second argument (don't flush the cached hierarchy, as Filament's
        // own makeChildSchema() does) is positional because Filament releases
        // before 5.8 don't have it; they ignore the extra argument.
        return EditorSchema::make($this->getLivewire())
            ->parentComponent($this, false)
            ->skipValidationWhen(fn (): bool => $this->isSelectionUnchanged());
    }

    /**
     * Whether the condition open in the editor still means exactly what it
     * did when the report was loaded.
     */
    public function isSelectionUnchanged(): bool
    {
        $ui = $this->getUi();

        if ($ui['mode'] !== 'edit' || $ui['selected'] === null) {
            return true;
        }

        $parsed = FilterTree::parsePath($ui['selected']);

        if ($parsed === null || $parsed['expression'] === null) {
            return true;
        }

        $expression = $this->getTree()->get("g{$parsed['group']}.e{$parsed['expression']}");
        $id = $expression['id'] ?? null;

        return $id !== null
            && isset($ui['original'][$id])
            && hash_equals($ui['original'][$id], FilterIssues::fingerprint($expression));
    }

    /**
     * @return array<Component>
     */
    protected function getEditorComponents(): array
    {
        $ui = $this->getUi();
        $model = $this->getModelClass();

        if ($ui['mode'] !== 'edit' || $ui['selected'] === null || $model === null || ! $this->isTrustedModel($model)) {
            return [];
        }

        $tree = $this->getTree();
        $node = $tree->get($ui['selected']);
        $parsed = FilterTree::parsePath($ui['selected']);

        if ($node === null || $parsed === null || $parsed['expression'] === null) {
            return [];
        }

        $statePath = $tree->keyedStatePathFor($ui['selected']) . '.data';

        $allowlist = $this->getAllowlist();

        if ($parsed['field'] !== null) {
            $relatedModel = FilterSentence::relatedModel($tree->get($tree->parentPath($ui['selected']))['data'] ?? [], $model);

            return $relatedModel === null ? [] : [
                Group::make(ConditionEditor::field($relatedModel, $allowlist))->statePath($statePath),
            ];
        }

        $components = match ($node['type'] ?? null) {
            'field_expression' => ConditionEditor::field($model, $allowlist),
            'relationship_expression' => ConditionEditor::relationship($model, $allowlist),
            'aggregate_expression' => $allowlist instanceof FilterAllowlist ? [] : ConditionEditor::aggregate($model),
            default => [],
        };

        return $components === [] ? [] : [Group::make($components)->statePath($statePath)];
    }

    // ------------------------------------------------------------------
    // Actions called from the view
    //
    // Each one re-renders only this field. Without that, Livewire re-renders
    // the whole form (in the report's edit modal: every tab and column) on
    // every click.
    // ------------------------------------------------------------------

    #[ExposedLivewireMethod]
    public function select(string $path): void
    {
        $this->partiallyRender();

        if (! $this->getTree()->exists($path)) {
            return;
        }

        $this->closePicker(restore: true);
        $this->updateUi(['selected' => $path, 'mode' => 'edit', 'target' => null]);
    }

    #[ExposedLivewireMethod]
    public function deselect(): void
    {
        $this->partiallyRender();

        $this->closePicker(restore: true);
        $this->updateUi(['selected' => null, 'mode' => null, 'target' => null]);
    }

    /**
     * @param  string  $kind  top | group | related | replace
     */
    #[ExposedLivewireMethod]
    public function openPicker(string $kind = 'top', ?string $path = null): void
    {
        $this->partiallyRender();

        $tree = $this->getTree();

        $target = match ($kind) {
            'group' => ($parsed = FilterTree::parsePath($path)) !== null && $parsed['expression'] === null && $tree->exists($path)
                ? ['kind' => 'group', 'group' => $parsed['group']]
                : null,
            'related' => ($tree->get($path)['type'] ?? null) === 'relationship_expression' && FilterTree::parsePath($path)['field'] === null
                ? ['kind' => 'related', 'path' => $path]
                : null,
            'replace' => ($tree->get($path)['type'] ?? null) === 'field_expression'
                ? ['kind' => 'replace', 'path' => $path]
                : null,
            default => ['kind' => 'top'],
        };

        if ($target === null) {
            return;
        }

        $this->closePicker(restore: true);
        $this->updateUi(['mode' => 'pick', 'target' => $target]);
    }

    #[ExposedLivewireMethod]
    public function cancelPicker(): void
    {
        $this->partiallyRender();

        $ui = $this->getUi();
        $this->closePicker(restore: true);

        $selected = $ui['selected'] !== null && $this->getTree()->exists($ui['selected']) ? $ui['selected'] : null;
        $this->updateUi(['mode' => $selected !== null ? 'edit' : null, 'selected' => $selected, 'target' => null]);
    }

    /**
     * Undoes the preparation for an "or" alternative or new set when the
     * picker is closed without adding anything.
     */
    private function closePicker(bool $restore): void
    {
        $target = $this->getUi()['target'];

        if (! $restore || ($target['kind'] ?? null) !== 'group') {
            return;
        }

        $tree = $this->getTree();
        $groupIndex = (int) ($target['group'] ?? -1);

        if (isset($target['restoreLogic']) && isset($tree->groups[$groupIndex])) {
            $tree->setGroupLogic($groupIndex, (string) $target['restoreLogic']);
        }

        if (($target['prune'] ?? false) === true) {
            $tree->pruneEmptyGroup($groupIndex);
        }

        $this->commit($tree);
    }

    #[ExposedLivewireMethod]
    public function pickField(string $field): void
    {
        $this->partiallyRender();

        $ui = $this->getUi();
        $target = $ui['target'] ?? ['kind' => 'top'];
        $tree = $this->getTree();
        $model = $this->getModelClass();

        $fieldModel = ($target['kind'] ?? null) === 'related'
            ? FilterSentence::relatedModel($tree->get($target['path'])['data'] ?? [], $model)
            : (($target['kind'] ?? null) === 'replace' && FilterTree::parsePath($target['path'])['field'] !== null
                ? FilterSentence::relatedModel($tree->get($tree->parentPath($target['path']))['data'] ?? [], $model)
                : $model);

        if (! $this->fieldExists($fieldModel, $field)) {
            return;
        }

        $expression = ConditionEditor::newFieldExpression($field, $fieldModel, $this->getAllowlist());

        if (($target['kind'] ?? null) === 'replace') {
            $existing = $tree->get($target['path']);

            if ($existing === null) {
                return;
            }

            $expression = $this->carryOver($existing, $expression, $fieldModel);
            $tree->replace($target['path'], $expression);

            if (! $this->commit($tree)) {
                return;
            }

            $this->updateUi(['selected' => $target['path'], 'mode' => 'edit', 'target' => null]);

            return;
        }

        $this->insert($tree, $target, $expression);
    }

    /**
     * @param  array<int, string>  $segments
     */
    #[ExposedLivewireMethod]
    public function pickRelated(array $segments, string $conditionType = 'has', ?string $field = null): void
    {
        $this->partiallyRender();

        $ui = $this->getUi();
        $target = $ui['target'] ?? ['kind' => 'top'];
        $model = $this->getModelClass();
        $segments = array_values(array_map(strval(...), array_slice($segments, 0, 3)));

        if (! in_array($target['kind'] ?? null, ['top', 'group', 'replace'], true) || ! $this->relationshipPathExists($model, $segments)) {
            return;
        }

        $relatedModel = FieldCatalog::relatedModel($model, implode('.', $segments));
        $conditions = [];

        if ($field !== null) {
            if (! $this->fieldExists($relatedModel, $field)) {
                return;
            }

            $conditions[] = ConditionEditor::newFieldExpression($field, $relatedModel, $this->getAllowlist());
        }

        $expression = ConditionEditor::newRelationshipExpression($segments, $conditionType, $conditions);
        $tree = $this->getTree();

        if ($target['kind'] === 'replace') {
            $parsed = FilterTree::parsePath($target['path']);

            if ($parsed === null || $parsed['field'] !== null || ! $tree->replace($target['path'], $expression) || ! $this->commit($tree)) {
                return;
            }

            $this->updateUi([
                'selected' => $conditions === [] ? $target['path'] : $target['path'] . '.f0',
                'mode' => 'edit',
                'target' => null,
            ]);

            return;
        }

        $path = $this->insert($tree, $target, $expression, select: false);

        if ($path !== null) {
            $this->updateUi(['selected' => $conditions === [] ? $path : $path . '.f0', 'mode' => 'edit', 'target' => null]);
        }
    }

    #[ExposedLivewireMethod]
    public function pickAggregate(): void
    {
        $this->partiallyRender();

        $ui = $this->getUi();
        $target = $ui['target'] ?? ['kind' => 'top'];

        if (! Utils::isAggregateFiltersEnabled() || $this->getAllowlist() instanceof FilterAllowlist || ! in_array($target['kind'] ?? null, ['top', 'group'], true)) {
            return;
        }

        $this->insert($this->getTree(), $target, ConditionEditor::newAggregateExpression($this->getModelClass()));
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $expression
     */
    private function insert(FilterTree $tree, array $target, array $expression, bool $select = true): ?string
    {
        $path = match ($target['kind'] ?? 'top') {
            'group' => $tree->addToGroup((int) $target['group'], $expression),
            'related' => $tree->addToRelated((string) $target['path'], $expression),
            default => $tree->addTopLevel($expression),
        };

        if ($path === null || ! $this->commit($tree)) {
            return null;
        }

        if ($select) {
            $this->updateUi(['selected' => $path, 'mode' => 'edit', 'target' => null]);
        }

        return $path;
    }

    /**
     * Keeps the operator and value when the new field has the same type, so
     * swapping "Created at" for "Updated at" doesn't lose the date.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $replacement
     * @return array<string, mixed>
     */
    private function carryOver(array $existing, array $replacement, ?string $model): array
    {
        $replacement['id'] = $existing['id'] ?? $replacement['id'];

        if (($existing['type'] ?? null) !== 'field_expression') {
            return $replacement;
        }

        $old = $existing['data'] ?? [];

        if (FieldCatalog::type($old['field'] ?? null, $model) !== FieldCatalog::type($replacement['data']['field'], $model)) {
            return $replacement;
        }

        foreach (['operator', 'value', 'value_array', 'value_start', 'value_end', 'date_unit'] as $key) {
            if (array_key_exists($key, $old)) {
                $replacement['data'][$key] = $old[$key];
            }
        }

        if (FieldCatalog::type($old['field'] ?? null, $model) === 'select') {
            $replacement['data']['value'] = null;
            $replacement['data']['value_array'] = [];
        }

        return $replacement;
    }

    #[ExposedLivewireMethod]
    public function setTopLogic(string $logic): void
    {
        $this->partiallyRender();

        $tree = $this->getTree();
        $tree->setTopLogic($logic);
        $this->commit($tree);
    }

    #[ExposedLivewireMethod]
    public function setGroupLogic(int $group, string $logic): void
    {
        $this->partiallyRender();

        $tree = $this->getTree();
        $tree->setGroupLogic($group, $logic);
        $this->commit($tree);
    }

    #[ExposedLivewireMethod]
    public function addAlternative(string $path): void
    {
        $this->partiallyRender();

        $tree = $this->getTree();
        $parsed = FilterTree::parsePath($path);

        if ($parsed === null || $parsed['expression'] === null || $parsed['field'] !== null || ! $tree->exists($path)) {
            return;
        }

        $this->closePicker(restore: true);
        $tree = $this->getTree();

        $wasGrouped = $tree->isGrouped();
        $count = count($tree->expressions($parsed['group']));
        $previousLogic = $tree->groupLogic($parsed['group']);
        $groupIndex = $tree->prepareAlternative($path);

        if ($groupIndex === null || ! $this->commit($tree)) {
            return;
        }

        $target = ['kind' => 'group', 'group' => $groupIndex];

        // Only a group that held this condition alone had its logic switched
        // to "or"; put it back if the alternative is never added.
        if ($count === 1 || ! $wasGrouped) {
            $target['restoreLogic'] = $count === 1 ? $previousLogic : FilterTree::AND;
        }

        $this->updateUi(['mode' => 'pick', 'target' => $target, 'selected' => $path]);
    }

    #[ExposedLivewireMethod]
    public function addSet(): void
    {
        $this->partiallyRender();

        $this->closePicker(restore: true);
        $tree = $this->getTree();
        $groupIndex = $tree->addSet();

        if (! $this->commit($tree)) {
            return;
        }

        $this->updateUi(['mode' => 'pick', 'target' => ['kind' => 'group', 'group' => $groupIndex, 'prune' => true]]);
    }

    #[ExposedLivewireMethod]
    public function remove(string $path): void
    {
        $this->partiallyRender();

        $tree = $this->getTree();

        if (! $tree->exists($path)) {
            return;
        }

        $this->closePicker(restore: true);
        $tree = $this->getTree();
        $next = $tree->remove($path);
        $this->commit($tree);

        if ($tree->groups === []) {
            $this->updateUi(['selected' => null, 'mode' => 'pick', 'target' => ['kind' => 'top']]);

            return;
        }

        $this->updateUi(['selected' => $next, 'mode' => $next !== null ? 'edit' : null, 'target' => null]);
    }

    #[ExposedLivewireMethod]
    public function duplicate(string $path): void
    {
        $this->partiallyRender();

        $tree = $this->getTree();

        if (! $tree->exists($path)) {
            return;
        }

        $this->closePicker(restore: true);
        $tree = $this->getTree();
        $copy = $tree->duplicate($path);

        if ($copy !== null && $this->commit($tree)) {
            $this->updateUi(['selected' => $copy, 'mode' => 'edit', 'target' => null]);
        }
    }

    #[ExposedLivewireMethod]
    public function ungroup(int $group): void
    {
        $this->partiallyRender();

        $tree = $this->getTree();
        $first = $tree->ungroup($group);

        if (! $this->commit($tree)) {
            return;
        }

        $this->updateUi(['selected' => $first, 'mode' => $first !== null ? 'edit' : null, 'target' => null]);
    }

    /**
     * Fields and further relationships for a relationship path the picker is
     * browsing.
     *
     * @param  array<int, string>  $segments
     * @return array<string, mixed>
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function relationshipOptions(array $segments): array
    {
        $model = $this->getModelClass();
        $segments = array_values(array_map(strval(...), array_slice($segments, 0, 3)));

        if (! $this->relationshipPathExists($model, $segments)) {
            return ['fields' => [], 'relationships' => []];
        }

        $relatedModel = FieldCatalog::relatedModel($model, implode('.', $segments));
        $label = $this->getAllowlist()?->relationships()[implode('.', $segments)]['label']
            ?? FieldCatalog::relationshipPathLabel($model, $segments);
        $noun = FieldCatalog::noun($label);

        return [
            'label' => $label,
            'noun' => $noun,
            'article' => FieldCatalog::article($noun),
            'plural' => Str::plural($noun),
            'fields' => $this->pickerFields($relatedModel),
            'relationships' => count($segments) < 3 ? $this->pickerRelationships($relatedModel, $segments) : [],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function searchRelated(string $term): array
    {
        $term = Str::limit($term, 80, '');

        if (! $this->getAllowlist() instanceof FilterAllowlist) {
            return FieldCatalog::searchRelatedFields($this->getModelClass(), $term);
        }

        $term = Str::lower(trim($term));
        $results = [];

        if ($term === '') {
            return [];
        }

        foreach ($this->pickerRelationships($this->getModelClass()) as $relationship) {
            $relationshipMatches = Str::contains(Str::lower($relationship['label']), $term);

            foreach ($this->pickerFields($relationship['model']) as $field) {
                if (! $relationshipMatches && ! Str::contains(Str::lower($field['label']), $term)) {
                    continue;
                }

                $results[] = [
                    'relationship' => $relationship['key'],
                    'relationshipLabel' => $relationship['label'],
                    'key' => $field['key'],
                    'label' => $field['label'],
                    'type' => $field['type'],
                ];

                if (count($results) >= 12) {
                    return $results;
                }
            }
        }

        return $results;
    }

    /**
     * Fields the picker offers for a model.
     *
     * @return array<int, array{key: string, label: string, type: string, custom: bool}>
     */
    public function pickerFields(?string $model): array
    {
        $allowlist = $this->getAllowlist();

        if (! $allowlist instanceof FilterAllowlist) {
            return FieldCatalog::fields($model);
        }

        if (blank($model)) {
            return [];
        }

        $fields = [];

        foreach ($allowlist->fields($model) as $key => $label) {
            $fields[] = [
                'key' => (string) $key,
                'label' => $label,
                'type' => FieldCatalog::type((string) $key, $model),
                'custom' => ModelService::isCustomField((string) $key),
            ];
        }

        return $fields;
    }

    /**
     * Relationships the picker offers from a model, reached through the
     * given parent segments.
     *
     * @param  array<int, string>  $segments
     * @return array<int, array{key: string, label: string, model: ?string}>
     */
    public function pickerRelationships(?string $model, array $segments = []): array
    {
        $allowlist = $this->getAllowlist();

        if (! $allowlist instanceof FilterAllowlist) {
            return FieldCatalog::relationships($model);
        }

        $relationships = [];

        foreach (ConditionEditor::allowedRelationships($allowlist, $segments) as $key => $label) {
            $relationships[] = [
                'key' => (string) $key,
                'label' => $label,
                'model' => $allowlist->relationships()[implode('.', [...$segments, $key])]['model'] ?? null,
            ];
        }

        return $relationships;
    }

    /**
     * Counts the records the current, unsaved filters match.
     *
     * @return array{count: ?int, message: ?string, error: ?string}
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function countMatchingRecords(): array
    {
        if (! $this->canCountMatches()) {
            return ['count' => null, 'message' => null, 'error' => null];
        }

        $model = $this->getModelClass();

        if ($model === null) {
            return ['count' => null, 'message' => null, 'error' => null];
        }

        if ($this->getIssues() !== []) {
            return ['count' => null, 'message' => null, 'error' => __('data-lens::data-lens.filter_builder.count.paused')];
        }

        $filters = $this->prepareForStorage($this->getState());
        $allowlist = $this->getAllowlist();

        if ($allowlist instanceof FilterAllowlist) {
            try {
                $filters = (new FilterConditionValidator($allowlist))->validate([
                    'filters' => $filters,
                    'global_logic_operator' => FilterTree::normalizeLogic($this->makeGetUtility()(self::GLOBAL_LOGIC_PATH), FilterTree::OR),
                ])['filters'];
            } catch (ValidationException) {
                return ['count' => null, 'message' => null, 'error' => __('data-lens::data-lens.filter_builder.count.unavailable')];
            }
        }

        // This runs a query from unsaved form state, which the browser can
        // change, so it only counts what the pickers would have offered.
        if (! $allowlist instanceof FilterAllowlist && (! $this->isTrustedModel($model) || ! $this->usesOnlyAvailableFields($filters, $model))) {
            return ['count' => null, 'message' => null, 'error' => __('data-lens::data-lens.filter_builder.count.unavailable')];
        }

        try {
            $reportClass = DataLens::customReportModel();
            /** @var CustomReport $report */
            $report = new $reportClass;
            $report->setAttribute('data_model', $model);
            $report->setAttribute('filters', $filters);

            /** @var Model $modelInstance */
            $modelInstance = new $model;
            $resolvedConnection = DataLens::resolveConnectionFor($modelInstance);
            if ($resolvedConnection !== null) {
                $modelInstance->setConnection($resolvedConnection);
            }

            $query = $modelInstance->newQuery();
            $this->applyTenantScope($query);

            TableFilterBuilder::apply(
                $query,
                $report->getAttribute('filters'),
                $model,
                LogicOperator::tryFrom(FilterTree::normalizeLogic($this->makeGetUtility()(self::GLOBAL_LOGIC_PATH), FilterTree::OR)),
                $report,
            );

            $count = $query->count();

            return [
                'count' => $count,
                'message' => trans_choice('data-lens::data-lens.filter_builder.count.result', $count, ['count' => number_format($count)]),
                'error' => null,
            ];
        } catch (MissingTenantException) {
            return ['count' => null, 'message' => null, 'error' => __('data-lens::data-lens.filter_builder.count.no_tenant')];
        } catch (Throwable $e) {
            report($e);

            return ['count' => null, 'message' => null, 'error' => __('data-lens::data-lens.filter_builder.count.failed')];
        }
    }

    /**
     * A model set with modelClass() or an allowlist comes from the developer, and
     * one saved on the record being edited comes from the database. Otherwise it
     * was read from form state, so it must be a model Data Lens offers for reports.
     */
    private function isTrustedModel(string $model): bool
    {
        if (filled($this->evaluate($this->modelClass)) || $this->getAllowlist() instanceof FilterAllowlist) {
            return true;
        }

        $record = $this->getRecord();

        if ($record instanceof Model && $record->getOriginal('data_model') === $model) {
            return ! ModelService::isDataLensModel($model);
        }

        return array_key_exists($model, ModelService::getAllModels());
    }

    /**
     * Whether every field and relationship the filters use is one the
     * pickers offer for its model.
     *
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function usesOnlyAvailableFields(array $groups, string $model): bool
    {
        $tree = new FilterTree($groups);

        foreach (array_keys($tree->groups) as $i) {
            foreach ($tree->expressions($i) as $expression) {
                if (! $this->expressionUsesOnlyAvailableFields($expression, $model)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $expression
     */
    private function expressionUsesOnlyAvailableFields(array $expression, ?string $model): bool
    {
        $data = is_array($expression['data'] ?? null) ? $expression['data'] : [];

        return match ($expression['type'] ?? null) {
            'field_expression' => $this->fieldExists($model, (string) ($data['field'] ?? ''))
                && (($data['value_source'] ?? null) !== 'field'
                    || blank($data['value_field'] ?? null)
                    || $this->fieldExists($model, (string) $data['value_field'])),
            'relationship_expression' => $this->relationshipPathExists($model, FilterSentence::relationshipSegments($data))
                && $this->allUseOnlyAvailableFields($data['fields'] ?? [], FilterSentence::relatedModel($data, $model)),
            'aggregate_expression' => $this->aggregateUsesOnlyAvailableFields($data, $model),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function aggregateUsesOnlyAvailableFields(array $data, ?string $model): bool
    {
        $relationship = (string) ($data['relationship'] ?? '');
        $aggregateFunction = (string) ($data['aggregate_function'] ?? '');

        if ($model === null || ! array_key_exists($relationship, ModelService::getRelationships($model, 'plural'))) {
            return false;
        }

        if ($aggregateFunction === '' || ! AggregateExpressionBuilder::isAllowedAggregateFunction($aggregateFunction)) {
            return false;
        }

        $relatedModel = FieldCatalog::relatedModel($model, $relationship);

        $isCountAll = ($data['field'] ?? null) === '*' && strtoupper(trim($aggregateFunction)) === 'COUNT';

        if (filled($data['field'] ?? null) && ! $isCountAll && ! $this->fieldExists($relatedModel, (string) $data['field'])) {
            return false;
        }

        return $this->allUseOnlyAvailableFields($data['settings']['aggregate_filters'] ?? $data['aggregate_filters'] ?? [], $relatedModel);
    }

    private function allUseOnlyAvailableFields(mixed $expressions, ?string $model): bool
    {
        if (blank($expressions)) {
            return true;
        }

        if (! is_array($expressions)) {
            return false;
        }

        foreach ($expressions as $expression) {
            if (! is_array($expression) || ! $this->expressionUsesOnlyAvailableFields($expression, $model)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Same tenant constraint ReportDataService adds to report queries.
     */
    private function applyTenantScope(Builder $query): void
    {
        if (! Utils::isTenantEnabled()) {
            return;
        }

        $model = $query->getModel();

        if (! TenantColumnInspector::shouldApplyTenantScope(new ($model::class), $model)) {
            return;
        }

        $tenantId = TenantResolver::tenantIdForQuery();

        if ($tenantId !== null) {
            $query->where($model->qualifyColumn(Utils::getTenantKeyName()), $tenantId);
        }
    }

    // ------------------------------------------------------------------
    // Helpers for the view and validation
    // ------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    public function getIssues(): array
    {
        $tree = $this->getTree();

        return $this->allowlistIssues($tree) + FilterIssues::collect($tree, $this->getModelClass());
    }

    /**
     * Conditions the allowlist refuses. These always block saving, even on
     * a condition that was stored that way.
     *
     * @return array<string, string>
     */
    private function allowlistIssues(FilterTree $tree): array
    {
        $allowlist = $this->getAllowlist();

        return $allowlist instanceof FilterAllowlist ? (new FilterConditionValidator($allowlist))->draftIssues($tree) : [];
    }

    /**
     * Issues on conditions that are new or were changed in this session.
     *
     * @return array<string, string>
     */
    public function getBlockingIssues(): array
    {
        $tree = $this->getTree();
        $original = $this->getUi()['original'];
        $blocking = [];

        foreach (FilterIssues::collect($tree, $this->getModelClass()) as $path => $message) {
            $parsed = FilterTree::parsePath($path);
            $expression = $tree->get("g{$parsed['group']}.e{$parsed['expression']}");
            $id = $expression['id'] ?? null;

            $unchanged = $id !== null
                && isset($original[$id])
                && hash_equals($original[$id], FilterIssues::fingerprint($expression));

            if (! $unchanged) {
                $blocking[$path] = $message;
            }
        }

        return $this->allowlistIssues($tree) + $blocking;
    }

    private function fieldExists(?string $model, string $field): bool
    {
        foreach ($this->pickerFields($model) as $entry) {
            if ($entry['key'] === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $segments
     */
    private function relationshipPathExists(?string $model, array $segments): bool
    {
        if ($model === null || $segments === []) {
            return false;
        }

        $current = $model;
        $parents = [];

        foreach ($segments as $segment) {
            $match = null;

            foreach ($this->pickerRelationships($current, $parents) as $relationship) {
                if ($relationship['key'] === $segment) {
                    $match = $relationship;

                    break;
                }
            }

            if ($match === null || $match['model'] === null) {
                return false;
            }

            $current = $match['model'];
            $parents[] = $segment;
        }

        return true;
    }

    public function getView(): string
    {
        return $this->view;
    }

    /**
     * Everything the Blade view needs, computed once per render.
     *
     * @return array<string, mixed>
     */
    public function getViewModel(): array
    {
        return (new FilterOutlineView($this))->toArray();
    }
}
