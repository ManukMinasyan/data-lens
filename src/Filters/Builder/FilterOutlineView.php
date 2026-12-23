<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use Filament\Support\Enums\IconSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Support\Utils;
use Throwable;

use function Filament\Support\generate_icon_html;

/**
 * Prepares everything the outline builder's Blade view renders.
 */
final class FilterOutlineView
{
    private readonly FilterTree $tree;

    private readonly ?string $model;

    /**
     * @var array{selected: ?string, mode: ?string, target: ?array<string, mixed>, original: array<string, string>}
     */
    private array $ui;

    /**
     * @var array<string, string>
     */
    private array $issues;

    /**
     * @var array<string, string>
     */
    private array $blocking;

    public function __construct(private readonly FilterOutlineField $field)
    {
        $this->tree = $field->getTree();
        $this->model = $field->getModelClass();
        $this->ui = $field->getUi();
        $this->issues = $field->getIssues();
        $this->blocking = $field->getBlockingIssues();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $items = $this->outlineItems();

        return [
            'items' => $items,
            'topLogic' => $this->tree->topLogic(),
            'isGrouped' => $this->tree->isGrouped(),
            'showTopLogic' => count($items) > 1,
            'hasConditions' => $this->tree->totalConditions() > 0,
            'conditionCount' => $this->tree->totalConditions(),
            'issueCount' => count($this->issues),
            'blockingCount' => count($this->blocking),
            'editor' => $this->editor(),
            'canCount' => $this->field->canCountMatches(),
            'aggregatesEnabled' => Utils::isAggregateFiltersEnabled() && ! $this->field->getAllowlist() instanceof FilterAllowlist,
            'model' => $this->model,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function outlineItems(): array
    {
        $items = [];
        $number = 0;
        $topLogic = $this->tree->topLogic();

        foreach ($this->tree->topItems() as $index => $item) {
            $number++;
            $connector = $index === 0 ? null : $topLogic;

            if ($item['kind'] === 'set') {
                $parsed = FilterTree::parsePath($item['path']);
                $groupLogic = $this->tree->groupLogic($parsed['group']);
                $members = [];

                foreach ($item['members'] as $memberIndex => $memberPath) {
                    $member = $this->expressionItem($memberPath);
                    $member['connector'] = $memberIndex === 0 ? null : $groupLogic;
                    $members[] = $member;
                }

                $items[] = [
                    'kind' => 'set',
                    'path' => $item['path'],
                    'group' => $parsed['group'],
                    'number' => $number,
                    'connector' => $connector,
                    'logic' => $groupLogic,
                    'title' => $groupLogic === FilterTree::OR
                        ? __('data-lens::data-lens.filter_builder.outline.any_of_these')
                        : __('data-lens::data-lens.filter_builder.outline.all_of_these'),
                    'members' => $members,
                    'empty' => $members === [],
                    'selected' => $this->isSelected($item['path']),
                ];

                continue;
            }

            $expression = $this->expressionItem($item['path']);
            $expression['number'] = $number;
            $expression['connector'] = $connector;
            $items[] = $expression;
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function expressionItem(string $path): array
    {
        $expression = $this->tree->get($path) ?? [];
        $type = $expression['type'] ?? null;
        $item = [
            'kind' => 'expression',
            'path' => $path,
            'type' => $type,
            'number' => null,
            'connector' => null,
            'segments' => FilterSentence::forExpression($expression, $this->model),
            'selected' => $this->isSelected($path),
            ...$this->issueFields($path),
            'subs' => [],
            'noun' => null,
            'hasSubIssue' => false,
        ];

        if ($type === 'relationship_expression') {
            $data = $expression['data'] ?? [];
            $relatedModel = FilterSentence::relatedModel($data, $this->model);
            $label = FieldCatalog::relationshipPathLabel($this->model, FilterSentence::relationshipSegments($data));
            $item['noun'] = $label === '' ? __('data-lens::data-lens.filter_builder.editor.related_record') : FieldCatalog::noun($label);

            foreach (array_values($data['fields'] ?? []) as $k => $condition) {
                $subPath = "{$path}.f{$k}";
                $item['subs'][] = [
                    'path' => $subPath,
                    'connector' => $k === 0
                        ? __('data-lens::data-lens.filter_builder.sentence.where')
                        : __('data-lens::data-lens.filter_builder.sentence.and'),
                    'segments' => FilterSentence::forField(is_array($condition) ? ($condition['data'] ?? []) : [], $relatedModel),
                    'selected' => $this->isSelected($subPath),
                    ...$this->issueFields($subPath),
                    'notApplied' => (bool) ($condition['data'][FilterOutlineField::NOT_APPLIED_FLAG] ?? false),
                ];

                if (isset($this->issues[$subPath])) {
                    $item['hasSubIssue'] = true;
                }
            }
        }

        return $item;
    }

    /**
     * @return array{issue: ?string, issueLevel: ?string, blocking: bool}
     */
    private function issueFields(string $path): array
    {
        $issue = $this->issues[$path] ?? null;

        return [
            'issue' => $issue,
            'issueLevel' => $issue === null ? null : FilterIssues::level($issue),
            'blocking' => isset($this->blocking[$path]),
        ];
    }

    private function isSelected(string $path): bool
    {
        return $this->ui['mode'] === 'edit' && $this->ui['selected'] === $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function editor(): array
    {
        if ($this->ui['mode'] === 'pick') {
            return $this->picker();
        }

        $path = $this->ui['selected'];

        if ($this->ui['mode'] !== 'edit' || $path === null || ! $this->tree->exists($path)) {
            return ['mode' => 'none'];
        }

        $parsed = FilterTree::parsePath($path);
        $node = $this->tree->get($path);

        if ($parsed['expression'] === null) {
            return $this->setEditor($path, $parsed['group']);
        }

        if ($parsed['field'] !== null) {
            return $this->subEditor($path, $node);
        }

        $data = $node['data'] ?? [];
        $type = $node['type'] ?? null;
        $isMember = $this->tree->isSetMember($path);
        $context = $this->context($path);

        $editor = [
            'mode' => match ($type) {
                'relationship_expression' => 'relationship',
                'aggregate_expression' => 'aggregate',
                default => 'field',
            },
            'path' => $path,
            'context' => $context,
            'back' => $isMember ? ['path' => "g{$parsed['group']}", 'label' => __('data-lens::data-lens.filter_builder.editor.back_to_set')] : null,
            ...$this->issueFields($path),
            'alternativeLabel' => $isMember
                ? __('data-lens::data-lens.filter_builder.editor.add_alternative')
                : __('data-lens::data-lens.filter_builder.editor.add_or'),
            'sentence' => $this->readsAs($node),
        ];

        if ($type === 'field_expression') {
            $fieldType = FieldCatalog::type($data['field'] ?? null, $this->model);
            $editor['title'] = FieldCatalog::fieldLabel($data['field'] ?? null, $this->model);
            $editor['typeLabel'] = __("data-lens::data-lens.filter_builder.types.{$fieldType}");
            $editor['custom'] = filled($data['field'] ?? null) && Str::contains((string) $data['field'], 'custom_fields');
        }

        if ($type === 'relationship_expression') {
            $relatedModel = FilterSentence::relatedModel($data, $this->model);
            $label = FieldCatalog::relationshipPathLabel($this->model, FilterSentence::relationshipSegments($data));
            $noun = $label === '' ? __('data-lens::data-lens.filter_builder.editor.related_record') : FieldCatalog::noun($label);
            $editor['title'] = $label === '' ? __('data-lens::data-lens.filter_builder.editor.related_records') : $label;
            $editor['noun'] = $noun;
            $editor['canAddSub'] = $relatedModel !== null;
            $editor['subs'] = [];

            foreach (array_values($data['fields'] ?? []) as $k => $condition) {
                $subPath = "{$path}.f{$k}";
                $editor['subs'][] = [
                    'path' => $subPath,
                    'connector' => $k === 0
                        ? __('data-lens::data-lens.filter_builder.sentence.where')
                        : __('data-lens::data-lens.filter_builder.sentence.and'),
                    'segments' => FilterSentence::forField(is_array($condition) ? ($condition['data'] ?? []) : [], $relatedModel),
                    ...$this->issueFields($subPath),
                ];
            }

            $editor['subsHelp'] = FilterSentence::conditionType($data) === 'has'
                ? __('data-lens::data-lens.filter_builder.editor.subs_help_has', ['noun' => $noun])
                : __('data-lens::data-lens.filter_builder.editor.subs_help_has_none', ['noun' => $noun, 'plural' => Str::plural($noun)]);
        }

        if ($type === 'aggregate_expression') {
            $editor['title'] = __('data-lens::data-lens.filter_builder.editor.aggregate_title');
        }

        return $editor;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function subEditor(string $path, array $node): array
    {
        $parentPath = (string) $this->tree->parentPath($path);
        $parent = $this->tree->get($parentPath) ?? [];
        $parentData = $parent['data'] ?? [];
        $relatedModel = FilterSentence::relatedModel($parentData, $this->model);
        $label = FieldCatalog::relationshipPathLabel($this->model, FilterSentence::relationshipSegments($parentData));
        $noun = $label === '' ? __('data-lens::data-lens.filter_builder.editor.related_record') : FieldCatalog::noun($label);
        $parsed = FilterTree::parsePath($path);
        $siblings = count($parentData['fields'] ?? []);
        $fieldType = FieldCatalog::type($node['data']['field'] ?? null, $relatedModel);

        $sentence = FilterSentence::plain(FilterSentence::forField($node['data'] ?? [], $relatedModel));
        $readsAs = FilterSentence::conditionType($parentData) === 'has'
            ? __('data-lens::data-lens.filter_builder.reads_as.sub_has', ['records' => $this->records(), 'article' => FieldCatalog::article($noun), 'noun' => $noun, 'condition' => $sentence])
            : __('data-lens::data-lens.filter_builder.reads_as.sub_has_none', ['records' => $this->records(), 'noun' => $noun, 'condition' => $sentence]);

        if ($siblings > 1) {
            $readsAs .= ' ' . trans_choice('data-lens::data-lens.filter_builder.reads_as.and_others', $siblings - 1, ['count' => $siblings - 1, 'noun' => $noun]);
        }

        $readsAs = str_ends_with($readsAs, '…') ? $readsAs : rtrim($readsAs, '.') . '.';

        return [
            'mode' => 'field',
            'path' => $path,
            'isSub' => true,
            'context' => __('data-lens::data-lens.filter_builder.editor.sub_context', ['position' => $parsed['field'] + 1, 'total' => $siblings, 'noun' => $noun]),
            'back' => [
                'path' => $parentPath,
                'label' => FilterSentence::plain(FilterSentence::forRelationshipHeading($parentData, $this->model)),
            ],
            ...$this->issueFields($path),
            'notApplied' => (bool) ($node['data'][FilterOutlineField::NOT_APPLIED_FLAG] ?? false),
            'title' => FieldCatalog::fieldLabel($node['data']['field'] ?? null, $relatedModel),
            'typeLabel' => __("data-lens::data-lens.filter_builder.types.{$fieldType}"),
            'custom' => Str::contains((string) ($node['data']['field'] ?? ''), 'custom_fields'),
            'sentence' => $readsAs,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function setEditor(string $path, int $groupIndex): array
    {
        $logic = $this->tree->groupLogic($groupIndex);
        $members = [];

        foreach (array_keys($this->tree->expressions($groupIndex)) as $j) {
            $memberPath = "g{$groupIndex}.e{$j}";
            $expression = $this->tree->get($memberPath) ?? [];
            $members[] = [
                'path' => $memberPath,
                'connector' => $j === 0 ? null : $logic,
                'segments' => FilterSentence::forExpression($expression, $this->model),
                ...$this->issueFields($memberPath),
            ];
        }

        $topLogic = $this->tree->topLogic();
        $parts = array_map(
            fn (array $member): string => FilterSentence::plainForExpression($this->tree->get($member['path']) ?? [], $this->model, plural: true),
            $members,
        );

        return [
            'mode' => 'set',
            'path' => $path,
            'group' => $groupIndex,
            'context' => $this->context($path),
            'logic' => $logic,
            'members' => $members,
            'ungroupNote' => $logic === $topLogic
                ? __('data-lens::data-lens.filter_builder.editor.ungroup_same')
                : __('data-lens::data-lens.filter_builder.editor.ungroup_changes', ['logic' => $topLogic === FilterTree::OR
                    ? __('data-lens::data-lens.filter_builder.outline.any')
                    : __('data-lens::data-lens.filter_builder.outline.all')]),
            'sentence' => $parts === []
                ? __('data-lens::data-lens.filter_builder.editor.empty_set')
                : __($logic === FilterTree::OR
                    ? 'data-lens::data-lens.filter_builder.reads_as.records_matching_any'
                    : 'data-lens::data-lens.filter_builder.reads_as.records_matching_all', [
                        'records' => $this->records(),
                        'conditions' => implode('; ', $parts),
                    ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function readsAs(array $node): string
    {
        $isRelationship = ($node['type'] ?? null) === 'relationship_expression';
        $sentence = FilterSentence::plainForExpression($node, $this->model, plural: $isRelationship);

        if ($isRelationship) {
            return $this->tidy(__('data-lens::data-lens.filter_builder.reads_as.records_that', ['records' => $this->records(), 'condition' => $sentence]));
        }

        return $this->tidy(__('data-lens::data-lens.filter_builder.reads_as.records_where', ['records' => $this->records(), 'condition' => $sentence]));
    }

    /**
     * The report's records in plain words, e.g. "Properties".
     */
    private function records(): string
    {
        if ($this->model === null) {
            return __('data-lens::data-lens.filter_builder.reads_as.records');
        }

        try {
            return ModelLabelResolver::plural($this->model);
        } catch (Throwable) {
            return __('data-lens::data-lens.filter_builder.reads_as.records');
        }
    }

    private function tidy(string $sentence): string
    {
        return preg_replace('/…\.$/u', '…', $sentence) ?? $sentence;
    }

    private function context(string $path): string
    {
        $items = $this->tree->topItems();
        $parsed = FilterTree::parsePath($path);

        foreach ($items as $index => $item) {
            if ($item['path'] === $path) {
                return $item['kind'] === 'set'
                    ? __('data-lens::data-lens.filter_builder.editor.set_context', ['position' => $index + 1, 'total' => count($items), 'count' => count($item['members'])])
                    : __('data-lens::data-lens.filter_builder.editor.condition_context', ['position' => $index + 1, 'total' => count($items)]);
            }

            if ($item['kind'] === 'set' && in_array($path, $item['members'], true)) {
                return __('data-lens::data-lens.filter_builder.editor.member_context', [
                    'position' => $index + 1,
                    'member' => $parsed['expression'] + 1,
                    'count' => count($item['members']),
                ]);
            }
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function picker(): array
    {
        $target = $this->ui['target'] ?? ['kind' => 'top'];
        $kind = $target['kind'] ?? 'top';
        $model = $this->model;
        $allowRelationships = true;
        $title = __('data-lens::data-lens.filter_builder.picker.title');
        $context = __('data-lens::data-lens.filter_builder.picker.context_new');

        if ($kind === 'group') {
            $title = __('data-lens::data-lens.filter_builder.picker.title_alternative');
            $context = __('data-lens::data-lens.filter_builder.picker.context_set');
        }

        if ($kind === 'related') {
            $data = $this->tree->get($target['path'] ?? null)['data'] ?? [];
            $model = FilterSentence::relatedModel($data, $this->model);
            $label = FieldCatalog::relationshipPathLabel($this->model, FilterSentence::relationshipSegments($data));
            $noun = FieldCatalog::noun($label);
            $allowRelationships = false;
            $title = __('data-lens::data-lens.filter_builder.picker.title_related', ['article' => FieldCatalog::article($noun), 'noun' => $noun]);
            $context = __('data-lens::data-lens.filter_builder.picker.context_related', ['noun' => $noun]);
        }

        if ($kind === 'replace') {
            $parsed = FilterTree::parsePath($target['path'] ?? null);

            if ($parsed !== null && $parsed['field'] !== null) {
                $model = FilterSentence::relatedModel($this->tree->get($this->tree->parentPath($target['path']))['data'] ?? [], $this->model);
                $allowRelationships = false;
            }

            $title = __('data-lens::data-lens.filter_builder.picker.title_replace');
            $context = __('data-lens::data-lens.filter_builder.picker.context_replace');
        }

        return [
            'mode' => 'pick',
            'kind' => $kind,
            'title' => $title,
            'context' => $context,
            'canCancel' => $this->tree->totalConditions() > 0 || $kind !== 'top',
            'fields' => array_map(fn (array $field): array => $field + ['icon' => self::typeIcon($field['type'])], $this->field->pickerFields($model)),
            'relationships' => $allowRelationships ? $this->field->pickerRelationships($model) : [],
            'allowRelationships' => $allowRelationships,
            'allowAggregate' => $allowRelationships && in_array($kind, ['top', 'group'], true) && Utils::isAggregateFiltersEnabled() && ! $this->field->getAllowlist() instanceof FilterAllowlist,
            'icons' => [
                'text' => self::typeIcon('text'),
                'number' => self::typeIcon('number'),
                'date' => self::typeIcon('date'),
                'boolean' => self::typeIcon('boolean'),
                'select' => self::typeIcon('select'),
                'relationship' => self::typeIcon('relationship'),
            ],
        ];
    }

    public static function typeIcon(string $type): string
    {
        $icon = match ($type) {
            'number' => Heroicon::Hashtag,
            'date' => Heroicon::CalendarDays,
            'boolean' => Heroicon::CheckCircle,
            'select' => Heroicon::ListBullet,
            'relationship' => Heroicon::Link,
            'search' => Heroicon::MagnifyingGlass,
            default => Heroicon::Bars3BottomLeft,
        };

        return (string) generate_icon_html($icon, size: IconSize::Small)?->toHtml();
    }
}
