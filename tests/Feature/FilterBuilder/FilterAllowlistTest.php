<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Padmission\DataLens\Filters\Allowlist\FilterConditionValidator;
use Padmission\DataLens\Filters\Allowlist\FilterLimits;
use Padmission\DataLens\Filters\Allowlist\ModelFilterAllowlist;
use Padmission\DataLens\Filters\Builder\ConditionEditor;
use Padmission\DataLens\Filters\Builder\FilterOutlineField;
use Padmission\DataLens\Filters\Builder\FilterTree;
use Padmission\DataLens\Tests\Fixtures\Filters\PostFilterAllowlist;
use Padmission\DataLens\Tests\Fixtures\Livewire\AllowlistedFilterForm;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\Ticket;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

function allowedCondition(string $field, ?string $operator, mixed $value = null, array $extra = []): array
{
    return ['type' => 'field_expression', 'data' => array_merge(['field' => $field, 'operator' => $operator, 'value' => $value], $extra)];
}

function allowedGroup(array $expressions, string $logic = 'and'): array
{
    return ['type' => 'filter_group', 'data' => ['logic_operator' => $logic, 'expressions' => $expressions]];
}

function allowedAuthor(array $fields, string $type = 'has', string $relationship = 'user'): array
{
    return ['type' => 'relationship_expression', 'data' => ['relationship' => $relationship, 'parent_relationship' => explode('.', $relationship)[0], 'condition_type' => $type, 'fields' => $fields]];
}

function allowlistValidator(FilterLimits $limits = new FilterLimits): FilterConditionValidator
{
    return new FilterConditionValidator(new PostFilterAllowlist($limits));
}

function ticketValidator(): FilterConditionValidator
{
    return new FilterConditionValidator(new class extends ModelFilterAllowlist
    {
        public function model(): string
        {
            return Ticket::class;
        }

        protected function fieldNames(string $model): array
        {
            return $model === Ticket::class ? ['priority'] : [];
        }

        public function relationships(): array
        {
            return [];
        }
    });
}

function allowlistMessage(string $key, array $replace = []): string
{
    return __("data-lens::data-lens.filter_builder.allowlist.{$key}", $replace);
}

function allowlistForm(array $filters = [], int $maxGroups = 10, int $maxConditions = 30): Testable
{
    return Livewire::test(AllowlistedFilterForm::class, ['filters' => $filters, 'maxGroups' => $maxGroups, 'maxConditions' => $maxConditions]);
}

function allowlistField(Testable $component): FilterOutlineField
{
    return collect($component->instance()->form->getFlatComponents(withHidden: true))
        ->first(fn ($candidate): bool => $candidate instanceof FilterOutlineField);
}

function allowlistCall(Testable $component, string $method, array $arguments = []): Testable
{
    return $component->call('callSchemaComponentMethod', allowlistField($component)->getKey(), $method, $arguments);
}

function allowlistGroups(Testable $component): array
{
    return array_values($component->get('data.filters') ?? []);
}

describe('validating conditions', function (): void {
    it('accepts allowlisted conditions and keeps only the keys the query engine reads', function (): void {
        $state = allowlistValidator()->validate([
            'filters' => [
                allowedGroup([
                    allowedCondition('title', 'equals', 'Oak', ['id' => 'abc', 'text_value' => 'Oak', 'value_array' => []]),
                    allowedAuthor([allowedCondition('name', 'contains', 'Ada')]),
                ]),
            ],
            'global_logic_operator' => 'or',
        ]);

        expect($state)->toBe([
            'filters' => [
                ['type' => 'filter_group', 'data' => ['logic_operator' => 'and', 'expressions' => [
                    ['type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'equals', 'value_source' => 'literal', 'value' => 'Oak']],
                    ['type' => 'relationship_expression', 'data' => ['relationship' => 'user', 'condition_type' => 'has', 'fields' => [
                        ['type' => 'field_expression', 'data' => ['field' => 'name', 'operator' => 'contains', 'value_source' => 'literal', 'value' => 'Ada']],
                    ]]],
                ]]],
            ],
            'global_logic_operator' => 'or',
        ]);
    });

    it('refuses conditions the allowlist does not list', function (array $expression, string $reason): void {
        expect(fn (): array => allowlistValidator()->validate(['filters' => [allowedGroup([$expression])]]))
            ->toThrow(ValidationException::class, allowlistMessage($reason, ['max' => $reason === 'whole_number' ? '10,000' : '2,000']));
    })->with([
        'unlisted field' => [allowedCondition('content', 'contains', 'x'), 'field_unavailable'],
        'unlisted operator' => [allowedCondition('title', 'contains', 'x'), 'operator_unavailable'],
        'unlisted relationship' => [allowedAuthor([allowedCondition('name', 'contains', 'x')], relationship: 'user.country'), 'relationship_unavailable'],
        'field the related model does not list' => [allowedAuthor([allowedCondition('email', 'contains', 'x')]), 'field_unavailable'],
        'disagreeing relationship spellings' => [['type' => 'relationship_expression', 'data' => ['relationship' => 'user', 'parent_relationship' => 'country', 'condition_type' => 'has', 'fields' => []]], 'relationship_unavailable'],
        'unknown related-records condition' => [allowedAuthor([], type: 'has_exactly'), 'choose_condition_type'],
        'related records inside related records' => [allowedAuthor([allowedAuthor([])]), 'condition_unsupported'],
        'aggregate' => [['type' => 'aggregate_expression', 'data' => ['relationship' => 'user', 'function' => 'count']], 'condition_unsupported'],
        'another field as the value' => [allowedCondition('published_at', 'after', null, ['value_source' => 'field', 'value_field' => 'deleted_at']), 'compare_field_unavailable'],
        'unlisted dynamic value' => [allowedCondition('published_at', 'after', null, ['value_source' => 'dynamic', 'value_dynamic' => 'start_of_time']), 'dynamic_unavailable'],
        'missing value' => [allowedCondition('title', 'equals', ''), 'needs_value'],
        'value over the length limit' => [allowedCondition('title', 'equals', str_repeat('a', 2001)), 'value_too_long'],
        'malformed date' => [allowedCondition('published_at', 'after', '01/02/2026'), 'invalid_date'],
        'reversed date range' => [allowedCondition('published_at', 'between', null, ['value_start' => '2026-02-01', 'value_end' => '2026-01-01']), 'range_order'],
        'relative amount out of range' => [allowedCondition('published_at', 'in_the_last', 0, ['date_unit' => 'days']), 'whole_number'],
        'non-array data' => [['type' => 'field_expression', 'data' => 'title'], 'condition_invalid'],
        'extra settings' => [allowedCondition('title', 'equals', 'Oak', ['settings' => ['aggregate_filters' => []]]), 'condition_unsupported'],
    ]);

    it('accepts an allowlisted dynamic value', function (): void {
        $state = allowlistValidator()->validate(['filters' => [allowedGroup([allowedCondition('published_at', 'after', null, ['value_source' => 'dynamic', 'value_dynamic' => 'today'])])]]);

        expect($state['filters'][0]['data']['expressions'][0]['data'])->toBe(['field' => 'published_at', 'operator' => 'after', 'value_source' => 'dynamic', 'value_dynamic' => 'today']);
    });

    it('accepts only the choices a select field offers', function (): void {
        $state = fn (array $choices): array => ['filters' => [allowedGroup([allowedCondition('priority', 'in', null, ['value_array' => $choices])])]];

        expect(ticketValidator()->validate($state(['2', 3]))['filters'][0]['data']['expressions'][0]['data']['value'])->toBe(['2', 3])
            ->and(fn (): array => ticketValidator()->validate($state(['2', '999'])))->toThrow(ValidationException::class, allowlistMessage('choice_unavailable'));
    });

    it('treats missing top-level logic as "or", as stored reports do', function (): void {
        expect(allowlistValidator()->validate(['filters' => []]))->toBe(['filters' => [], 'global_logic_operator' => 'or']);
    });

    it('treats missing top-level logic as the default the host gives', function (): void {
        $validator = new FilterConditionValidator(new PostFilterAllowlist, defaultLogic: FilterTree::AND);

        expect($validator->validate(['filters' => []]))->toBe(['filters' => [], 'global_logic_operator' => 'and']);
    });

    it('refuses filters or logic that are present but null', function (array $state, string $reason): void {
        expect(fn (): array => allowlistValidator()->validate($state))->toThrow(ValidationException::class, allowlistMessage($reason));
    })->with([
        'null filters' => [['filters' => null], 'invalid'],
        'null logic' => [['filters' => [], 'global_logic_operator' => null], 'choose_logic'],
    ]);

    it('refuses a nested relationship whose parent path is not listed', function (): void {
        $allowlist = new class extends PostFilterAllowlist
        {
            public function relationships(): array
            {
                return ['user.country' => ['model' => Country::class, 'label' => 'Author country']];
            }
        };

        expect(fn (): array => (new FilterConditionValidator($allowlist))->validate(['filters' => [allowedGroup([allowedAuthor([], relationship: 'user.country')])]]))
            ->toThrow(ValidationException::class);
    });

    it('refuses filters over the allowlist limits', function (array $state, FilterLimits $limits): void {
        expect(fn (): array => allowlistValidator($limits)->validate($state))->toThrow(ValidationException::class);
    })->with([
        'too many groups' => [
            ['filters' => [allowedGroup([allowedCondition('title', 'equals', 'a')]), allowedGroup([allowedCondition('title', 'equals', 'b')])]],
            new FilterLimits(groups: 1),
        ],
        'too many conditions, counting related ones' => [
            ['filters' => [allowedGroup([allowedCondition('title', 'equals', 'a'), allowedAuthor([allowedCondition('name', 'equals', 'b')])])]],
            new FilterLimits(conditions: 2),
        ],
        'an empty group' => [['filters' => [allowedGroup([])]], new FilterLimits],
        'a group without logic' => [['filters' => [['type' => 'filter_group', 'data' => ['expressions' => [allowedCondition('title', 'equals', 'a')]]]]], new FilterLimits],
        'an unknown logic operator' => [['filters' => [], 'global_logic_operator' => 'xor'], new FilterLimits],
        'filters that are not a list' => [['filters' => 'title'], new FilterLimits],
    ]);
});

describe('draft issues', function (): void {
    it('reports each problem on the condition that has it', function (): void {
        $tree = FilterTree::from([
            allowedGroup([
                allowedCondition('title', 'equals', 'fine'),
                allowedCondition('content', 'contains', 'x'),
                allowedAuthor([allowedCondition('name', 'contains', 'ok'), allowedCondition('name', 'contains', str_repeat('a', 2001))]),
            ]),
            allowedGroup([allowedCondition('title', 'equals', 'past the limit')]),
        ], 'and');

        $issues = allowlistValidator(new FilterLimits(groups: 1))->draftIssues($tree);

        expect($issues)->toBe([
            'g0.e1' => __('data-lens::data-lens.filter_builder.allowlist.field_unavailable'),
            'g0.e2.f1' => __('data-lens::data-lens.filter_builder.allowlist.value_too_long', ['max' => '2,000']),
            'g1.e0' => __('data-lens::data-lens.filter_builder.allowlist.too_many_groups', ['max' => 1]),
        ]);
    });

    it('reports a complete condition that validating would refuse', function (): void {
        $tree = FilterTree::from([
            allowedGroup([
                allowedCondition('published_at', 'after', '01/02/2026'),
                allowedCondition('published_at', 'in_the_last', 20000, ['date_unit' => 'days']),
                allowedCondition('published_at', 'in_the_last', 5, ['date_unit' => 'fortnights']),
                allowedCondition('published_at', 'after', null, ['date_value' => '2026-01-01']),
            ]),
        ], 'and');

        expect(allowlistValidator()->draftIssues($tree))->toBe([
            'g0.e0' => allowlistMessage('invalid_date'),
            'g0.e1' => allowlistMessage('whole_number', ['max' => '10,000']),
            'g0.e2' => allowlistMessage('date_unit'),
        ]);
    });

    it('reports a choice the select field does not offer', function (): void {
        $tree = FilterTree::from([allowedGroup([allowedCondition('priority', 'in', null, ['value_array' => ['999']])])], 'and');

        expect(ticketValidator()->draftIssues($tree))->toBe(['g0.e0' => allowlistMessage('choice_unavailable')]);
    });

    it('reports group logic and related-records conditions that validating would refuse', function (): void {
        $tree = FilterTree::from([
            allowedGroup([allowedCondition('title', 'equals', 'a')], 'xor'),
            allowedGroup([allowedAuthor([allowedCondition('name', 'contains', 'Ada')], type: 'has_exactly')]),
        ], 'and');

        expect(allowlistValidator()->draftIssues($tree))->toBe([
            'g0.e0' => allowlistMessage('choose_group_logic'),
            'g1.e0' => allowlistMessage('choose_condition_type'),
        ]);
    });

    it('leaves incomplete conditions to the builder', function (): void {
        $tree = FilterTree::from([allowedGroup([allowedCondition('title', null)])], 'and');

        expect(allowlistValidator()->draftIssues($tree))->toBe([]);
    });
});

describe('the outline builder with an allowlist', function (): void {
    it('offers only allowlisted fields and relationships', function (): void {
        $field = allowlistField(allowlistForm());

        expect($field->getModelClass())->toBe(Post::class)
            ->and(array_column($field->pickerFields(Post::class), 'key'))->toEqualCanonicalizing(['title', 'published_at', 'created_at'])
            ->and(array_column($field->pickerRelationships(Post::class), 'key'))->toBe(['user'])
            ->and($field->relationshipOptions(['user']))->toMatchArray(['label' => 'Author'])
            ->and(array_column($field->relationshipOptions(['user'])['fields'], 'key'))->toBe(['name'])
            ->and($field->relationshipOptions(['country']))->toBe(['fields' => [], 'relationships' => []])
            ->and(array_column($field->searchRelated('a'), 'key'))->toBe(['name'])
            ->and($field->getViewModel()['editor']['allowAggregate'])->toBeFalse();
    });

    it('refuses fields, relationships and aggregates the allowlist does not list', function (): void {
        $component = allowlistForm();

        allowlistCall($component, 'pickField', ['field' => 'content']);
        allowlistCall($component, 'pickRelated', ['segments' => ['user'], 'field' => 'email']);
        allowlistCall($component, 'pickRelated', ['segments' => ['country']]);
        allowlistCall($component, 'pickAggregate');

        expect(allowlistGroups($component))->toBe([]);
    });

    it('starts a new condition on an operator the allowlist allows', function (): void {
        $component = allowlistForm();

        allowlistCall($component, 'pickField', ['field' => 'title']);

        expect(allowlistGroups($component)[0]['data']['expressions'][0]['data'])->toMatchArray(['field' => 'title', 'operator' => 'equals'])
            ->and(array_merge(...array_column(ConditionEditor::operatorGroups('title', Post::class, 'contains', new PostFilterAllowlist), 'options')))
            ->toHaveKeys(['equals', 'starts_with'])
            ->not->toHaveKey('contains');
    });

    it('refuses a change that adds a group past the limit and keeps the conditions', function (): void {
        $component = allowlistForm([
            allowedGroup([allowedCondition('title', 'equals', 'a')]),
            allowedGroup([allowedCondition('title', 'equals', 'b')]),
        ], maxGroups: 2);

        allowlistCall($component, 'addSet');
        allowlistCall($component, 'addAlternative', ['path' => 'g0.e0']);

        expect(allowlistGroups($component))->toHaveCount(2)
            ->and(allowlistField($component)->getTree()->totalConditions())->toBe(2);

        $component->assertNotified(__('data-lens::data-lens.filter_builder.allowlist.too_many_groups', ['max' => 2]));
    });

    it('refuses a change that adds a condition past the limit', function (): void {
        $component = allowlistForm([allowedGroup([allowedCondition('title', 'equals', 'a'), allowedCondition('title', 'equals', 'b')])], maxConditions: 2);

        allowlistCall($component, 'duplicate', ['path' => 'g0.e0']);
        allowlistCall($component, 'openPicker', ['kind' => 'top']);
        allowlistCall($component, 'pickField', ['field' => 'published_at']);

        expect(allowlistField($component)->getTree()->totalConditions())->toBe(2);

        $component->assertNotified(__('data-lens::data-lens.filter_builder.allowlist.too_many_conditions', ['max' => 2]));
    });

    it('shows a draft that breaks the allowlist so it can be fixed or removed', function (): void {
        $component = allowlistForm([
            allowedGroup([allowedCondition('title', 'equals', 'keep'), allowedCondition('content', 'contains', 'forbidden')]),
            allowedGroup([allowedCondition('title', 'equals', 'past the limit')]),
        ], maxGroups: 1);
        $field = allowlistField($component);

        expect($field->getTree()->totalConditions())->toBe(3)
            ->and($field->getBlockingIssues())->toHaveKeys(['g0.e1', 'g1.e0'])
            ->and($field->countMatchingRecords()['count'])->toBeNull();

        allowlistCall($component, 'setTopLogic', ['logic' => 'or']);
        expect(allowlistField($component)->getTree()->totalConditions())->toBe(3);

        allowlistCall($component, 'remove', ['path' => 'g1.e0']);
        allowlistCall($component, 'remove', ['path' => 'g0.e1']);

        expect(allowlistField($component)->getTree()->totalConditions())->toBe(1)
            ->and(allowlistField($component)->getBlockingIssues())->toBe([]);
    });

    it('counts only conditions the allowlist accepts', function (): void {
        Post::query()->insert([
            ['title' => 'Alpha', 'content' => 'x', 'created_at' => now(), 'updated_at' => now()],
            ['title' => 'Beta', 'content' => 'x', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $field = allowlistField(allowlistForm([allowedGroup([allowedCondition('title', 'equals', 'Alpha')])]));

        expect($field->countMatchingRecords())->toMatchArray(['count' => 1, 'error' => null]);
    });

    it('ignores a selection or picker target that points nowhere', function (): void {
        $component = allowlistForm([allowedGroup([allowedCondition('title', 'equals', 'a')])]);
        $component->set('data.' . FilterOutlineField::UI_STATE_PATH, [
            'selected' => 'g5.e0',
            'mode' => 'pick',
            'target' => ['kind' => 'related', 'path' => 'g0.e0'],
            'original' => ['x' => ['not a string']],
        ]);

        expect(allowlistField($component)->getUi())->toBe(['selected' => null, 'mode' => null, 'target' => null, 'original' => []]);
    });
});
