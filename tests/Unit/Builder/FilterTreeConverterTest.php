<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Builder\FilterTreeConverter;
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Filters\Allowlist\FilterConditionValidator;
use Padmission\DataLens\Tests\Fixtures\Filters\PostFilterAllowlist;

uses(RefreshDatabase::class);

function storedJson(): array
{
    return [
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'label' => 'Created',
                            'field' => 'created_at',
                            'operator' => 'between',
                            'value' => null,
                            'value_start' => '2026-01-01',
                            'value_end' => '2026-12-31',
                            'date_value' => null,
                            'date_value_start' => '2026-01-01',
                            'date_value_end' => '2026-12-31',
                            'date_unit' => 'days',
                            'value_source' => null,
                            'value_field' => null,
                            'value_dynamic' => null,
                            'settings' => ['timezone' => 'UTC'],
                        ],
                        'id' => 'condition-date',
                    ],
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'label' => null,
                            'field' => 'custom_fields::priority',
                            'operator' => 'equals',
                            'value' => 'high',
                            'value_start' => null,
                            'value_end' => null,
                            'date_value' => null,
                            'date_value_start' => null,
                            'date_value_end' => null,
                            'date_unit' => null,
                            'value_source' => 'static',
                            'value_field' => 'priority_copy',
                            'value_dynamic' => 'today',
                            'settings' => [],
                        ],
                        'id' => 'condition-custom-field',
                    ],
                    [
                        'type' => 'relationship_expression',
                        'data' => [
                            'fields' => [
                                [
                                    'id' => 'condition-author',
                                    'type' => 'field_expression',
                                    'data' => ['field' => 'name', 'operator' => 'equals', 'value' => 'Ada'],
                                ],
                            ],
                            'relationship' => 'user.country',
                            'parent_relationship' => 'user',
                            'child_relationship' => 'country',
                            'third_level_relationship' => null,
                            'condition_type' => 'doesnt_have',
                        ],
                        'id' => 'condition-relationship',
                    ],
                    [
                        'type' => 'aggregate_expression',
                        'data' => [
                            'relationship' => 'comments',
                            'aggregate_function' => 'count',
                            'field' => 'id',
                            'operator' => 'greater_than',
                            'value' => 3,
                            'value_start' => null,
                            'value_end' => null,
                            'settings' => ['precision' => 1],
                            'aggregate_filters' => [['field' => 'status', 'operator' => 'equals', 'value' => 'open']],
                            'aggregate_filters_logic_operator' => 'or',
                            'type' => null,
                            'parent_relationship' => null,
                            'child_relationship' => null,
                            'third_level_relationship' => null,
                            'fields' => [],
                        ],
                        'id' => 'condition-aggregate',
                    ],
                ],
                'logic_operator' => 'and',
            ],
            'id' => 'group-one',
            'order' => 0,
        ],
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'label' => null,
                            'field' => 'title',
                            'operator' => 'starts_with',
                            'value' => 'A',
                            'value_start' => null,
                            'value_end' => null,
                            'date_value' => null,
                            'date_value_start' => null,
                            'date_value_end' => null,
                            'date_unit' => null,
                            'value_source' => null,
                            'value_field' => null,
                            'value_dynamic' => null,
                            'settings' => [],
                        ],
                        'id' => 'condition-title',
                    ],
                ],
                'logic_operator' => 'or',
            ],
            'id' => 'group-two',
            'order' => 1,
        ],
    ];
}

function allowedBuilderTree(): array
{
    return [
        'filters' => [
            [
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'expressions' => [
                        ['type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'equals', 'value' => 'Hello']],
                        ['type' => 'relationship_expression', 'data' => [
                            'relationship' => 'user',
                            'parent_relationship' => 'user',
                            'condition_type' => 'has',
                            'fields' => [
                                ['type' => 'field_expression', 'data' => ['field' => 'name', 'operator' => 'equals', 'value' => 'Ada']],
                            ],
                        ]],
                    ],
                ],
            ],
            [
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'or',
                    'expressions' => [
                        ['type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'starts_with', 'value' => 'A']],
                    ],
                ],
            ],
        ],
    ];
}

function asJson(array $groups): array
{
    return array_map(fn (FilterGroupData $group): array => json_decode($group->toJson(), true), $groups);
}

function carriesEveryKey(array $actual, array $expected): bool
{
    foreach ($expected as $key => $value) {
        if (! array_key_exists($key, $actual)) {
            return false;
        }

        if (is_array($value) ? ! is_array($actual[$key]) || ! carriesEveryKey($actual[$key], $value) : $actual[$key] !== $value) {
            return false;
        }
    }

    return true;
}

test('storage groups serialise to the raw json the classic repeater writes', function (): void {
    $groups = array_map(FilterGroupData::from(...), storedJson());

    expect(asJson($groups))->toBe(storedJson());
});

test('stored groups survive the builder tree in both directions with every key', function (): void {
    $converter = app(FilterTreeConverter::class);
    $groups = array_map(FilterGroupData::from(...), storedJson());

    $tree = $converter->toBuilderTree($groups);
    $restored = $converter->toStorage($tree);

    expect($tree['filters'])->toBe(storedJson())
        ->and($restored[0])->toBeInstanceOf(FilterGroupData::class)
        ->and(asJson($restored))->toBe(storedJson());
});

test('raw stored arrays also convert to the builder tree unchanged', function (): void {
    expect(app(FilterTreeConverter::class)->toBuilderTree(storedJson()))->toBe(['filters' => storedJson()]);
});

test('builder tree holds only filters so the validator applies its default logic', function (): void {
    $tree = app(FilterTreeConverter::class)->toBuilderTree(array_map(FilterGroupData::from(...), storedJson()));

    expect(array_keys($tree))->toBe(['filters'])
        ->and($tree['filters'])->toHaveCount(2)
        ->and($tree['filters'][0]['data']['logic_operator'])->toBe('and');
});

test('produces a tree FilterConditionValidator accepts', function (): void {
    $validator = new FilterConditionValidator(new PostFilterAllowlist);
    $converter = app(FilterTreeConverter::class);
    $groups = $converter->toStorage(allowedBuilderTree());

    $validated = $validator->validate($converter->toBuilderTree($groups));

    expect($validated['filters'])->toHaveCount(2)
        ->and($validated['global_logic_operator'])->toBe('or');
});

test('converts a validated tree to stored groups carrying the validated conditions', function (): void {
    $validator = new FilterConditionValidator(new PostFilterAllowlist);
    $validated = $validator->validate(allowedBuilderTree());

    $groups = asJson(app(FilterTreeConverter::class)->toStorage($validated));

    expect($groups)->toHaveCount(2)
        ->and($groups[0]['id'])->toBeString()->not->toBeEmpty()
        ->and($groups[0]['id'])->not->toBe($groups[1]['id']);

    foreach ($validated['filters'] as $index => $group) {
        expect($groups[$index]['data']['logic_operator'])->toBe($group['data']['logic_operator'])
            ->and($groups[$index]['data']['expressions'])->toHaveCount(count($group['data']['expressions']));

        foreach ($group['data']['expressions'] as $position => $condition) {
            expect(carriesEveryKey($groups[$index]['data']['expressions'][$position], $condition))->toBeTrue();
        }
    }

    $title = $groups[0]['data']['expressions'][0];
    $author = $groups[0]['data']['expressions'][1];

    expect($title['data']['field'])->toBe('title')
        ->and($title['data']['operator'])->toBe('equals')
        ->and($title['data']['value'])->toBe('Hello')
        ->and($author['type'])->toBe('relationship_expression')
        ->and($author['data']['relationship'])->toBe('user')
        ->and($author['data']['fields'][0]['data']['field'])->toBe('name')
        ->and($author['data']['fields'][0]['data']['value'])->toBe('Ada')
        ->and($groups[1]['data']['logic_operator'])->toBe('or')
        ->and($groups[1]['data']['expressions'][0]['data']['operator'])->toBe('starts_with');
});

test('an empty tree converts to no groups', function (): void {
    $converter = app(FilterTreeConverter::class);

    expect($converter->toStorage(['filters' => []]))->toBe([])
        ->and($converter->toBuilderTree([]))->toBe(['filters' => []]);
});
