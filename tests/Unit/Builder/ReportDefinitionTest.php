<?php

declare(strict_types=1);

use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportImpact;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Tests\Fixtures\Models\Post;

function assertPlainArrays(mixed $value): void
{
    expect($value)->not->toBeObject();

    if (is_array($value)) {
        foreach ($value as $item) {
            assertPlainArrays($item);
        }
    }
}

test('hydrates a definition from snake case input and back to storage shape', function (): void {
    $definition = ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => [['field' => 'title', 'label' => 'Title', 'type' => 'text', 'classification' => 'simple']],
        'filter_groups' => [['type' => 'filter_group', 'data' => ['logic_operator' => 'and', 'expressions' => []]]],
        'summaries' => [['id' => null, 'name' => 'By author', 'configuration' => ['grouping' => ['columns' => [['field_name' => 'user.name']]], 'aggregations' => []]]],
    ]);

    expect($definition->dataModel)->toBe(Post::class)
        ->and($definition->columns[0])->toBeInstanceOf(ColumnData::class)
        ->and($definition->filterGroups[0])->toBeInstanceOf(FilterGroupData::class)
        ->and($definition->toArray()['data_model'])->toBe(Post::class)
        ->and($definition->toArray()['columns'][0]['field'])->toBe('title')
        ->and($definition->summaries[0]->id)->toBeNull()
        ->and($definition->summaries[0]->name)->toBe('By author')
        ->and($definition->summaries[0]->configuration['grouping']['columns'][0]['field_name'])->toBe('user.name');
});

test('filter groups and summaries default to empty lists', function (): void {
    $definition = ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => [['field' => 'title', 'label' => 'Title', 'type' => 'text']],
    ]);

    expect($definition->filterGroups)->toBe([])
        ->and($definition->summaries)->toBe([]);
});

test('reports impact on others only for shares, schedules, widgets or api', function (array $attributes, bool $expected): void {
    $impact = new ReportImpact(...array_merge([
        'sharedUsers' => 0,
        'schedules' => 0,
        'summaries' => 0,
        'dashboardWidgets' => 0,
        'apiEnabled' => false,
    ], $attributes));

    expect($impact->affectsOthers())->toBe($expected);
})->with([
    'nothing' => [[], false],
    'summaries only' => [['summaries' => 3], false],
    'shared users' => [['sharedUsers' => 1], true],
    'schedules' => [['schedules' => 1], true],
    'dashboard widgets' => [['dashboardWidgets' => 2], true],
    'api on' => [['apiEnabled' => true], true],
]);

test('storage array is plain at every nested level in the stored shape', function (): void {
    $definition = ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => [['field' => 'title', 'label' => 'Title', 'type' => 'text', 'classification' => 'simple']],
        'filter_groups' => [[
            'type' => 'filter_group',
            'id' => 'group-one',
            'data' => ['logic_operator' => 'or', 'expressions' => [
                ['id' => 'condition-one', 'type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'equals', 'value' => 'Hello']],
                ['id' => 'condition-two', 'type' => 'relationship_expression', 'data' => ['relationship' => 'user', 'condition_type' => 'has', 'fields' => [
                    ['id' => 'condition-three', 'type' => 'field_expression', 'data' => ['field' => 'name', 'operator' => 'equals', 'value' => 'Ada']],
                ]]],
            ]],
        ]],
        'summaries' => [['id' => 4, 'name' => 'By author', 'configuration' => ['grouping' => []]]],
    ]);

    $array = $definition->toArray();
    $expressions = $array['filter_groups'][0]['data']['expressions'];

    assertPlainArrays($array);

    expect($expressions[0]['type'])->toBe('field_expression')
        ->and($expressions[0]['data']['field'])->toBe('title')
        ->and($expressions[0]['id'])->toBe('condition-one')
        ->and($expressions[1]['data']['fields'][0]['data']['value'])->toBe('Ada')
        ->and($array['filter_groups'][0]['data']['logic_operator'])->toBe('or')
        ->and($array['columns'][0]['type'])->toBe('text')
        ->and($array['summaries'][0])->toBe(['id' => 4, 'name' => 'By author', 'configuration' => ['grouping' => []]]);
});

test('a plain storage array hydrates back to an equal definition', function (): void {
    $definition = ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => [['field' => 'title', 'label' => 'Title', 'type' => 'text']],
        'filter_groups' => [['type' => 'filter_group', 'id' => 'g', 'data' => ['logic_operator' => 'and', 'expressions' => [
            ['id' => 'c', 'type' => 'field_expression', 'data' => ['field' => 'title', 'operator' => 'equals', 'value' => 'x']],
        ]]]],
    ]);

    expect(ReportDefinition::from($definition->toArray())->toArray())->toBe($definition->toArray());
});

test('null filter groups, summaries and columns are read as empty lists', function (): void {
    $definition = ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => null,
        'filter_groups' => null,
        'summaries' => null,
    ]);

    expect($definition->columns)->toBe([])
        ->and($definition->filterGroups)->toBe([])
        ->and($definition->summaries)->toBe([]);
});

test('a summary without an id key hydrates with a null id', function (): void {
    $definition = ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => [['field' => 'title', 'label' => 'Title', 'type' => 'text']],
        'summaries' => [['name' => 'By author', 'configuration' => []]],
    ]);

    expect($definition->summaries[0]->id)->toBeNull();
});
