<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('Relationship Filter Text Value', function () {

    test('text value is preserved when saving relationship filter with text condition via model', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->create([
            'name' => 'Relationship Text Filter Test',
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
            'filters' => [
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'expressions' => [
                            [
                                'type' => 'relationship_expression',
                                'data' => [
                                    'parent_relationship' => 'posts',
                                    'child_relationship' => null,
                                    'third_level_relationship' => null,
                                    'relationship' => 'posts',
                                    'condition_type' => 'has',
                                    'fields' => [
                                        [
                                            'type' => 'field_expression',
                                            'data' => [
                                                'field' => 'title',
                                                'operator' => 'starts_with',
                                                'value' => 'barev',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        // Verify the text value was saved correctly
        $filterGroup = $report->filters[0];
        expect($filterGroup->type)->toBe('filter_group');

        $relationshipExpression = $filterGroup->data->expressions[0];
        expect($relationshipExpression->type)->toBe('relationship_expression');
        expect($relationshipExpression->data->relationship)->toBe('posts');

        $fieldExpression = $relationshipExpression->data->fields[0];
        // fields is stored as raw array in RelationshipExpressionContent
        expect($fieldExpression['type'])->toBe('field_expression');
        expect($fieldExpression['data']['field'])->toBe('title');
        expect($fieldExpression['data']['operator'])->toBe('starts_with');
        expect($fieldExpression['data']['value'])->toBe('barev')
            ->not->toBe(0)
            ->not->toBe('0');
    });

    test('can load edit page with relationship filter containing text value', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->create([
            'name' => 'Edit Relationship Text Filter Test',
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
            'filters' => [
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'expressions' => [
                            [
                                'type' => 'relationship_expression',
                                'data' => [
                                    'parent_relationship' => 'posts',
                                    'child_relationship' => null,
                                    'third_level_relationship' => null,
                                    'relationship' => 'posts',
                                    'condition_type' => 'has',
                                    'fields' => [
                                        [
                                            'type' => 'field_expression',
                                            'data' => [
                                                'field' => 'title',
                                                'operator' => 'contains',
                                                'value' => 'test title',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        Livewire::test(EditCustomReport::class, [
            'record' => $report->id,
        ])
            ->assertSuccessful()
            ->assertSee('Edit Relationship Text Filter Test');

        // Verify the text value is still correct after loading
        $report->refresh();
        $fieldExpression = $report->filters[0]->data->expressions[0]->data->fields[0];
        // fields is stored as raw array in RelationshipExpressionContent
        expect($fieldExpression['data']['value'])->toBe('test title')
            ->not->toBe(0)
            ->not->toBe('0');
    });

    test('field filter text value is preserved when saving', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->create([
            'name' => 'Field Text Filter Test',
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
            'filters' => [
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'expressions' => [
                            [
                                'type' => 'field_expression',
                                'data' => [
                                    'field' => 'name',
                                    'operator' => 'starts_with',
                                    'value' => 'hello world',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        $fieldExpression = $report->filters[0]->data->expressions[0];
        expect($fieldExpression->type)->toBe('field_expression');
        expect($fieldExpression->data->field)->toBe('name');
        expect($fieldExpression->data->operator)->toBe('starts_with');
        expect($fieldExpression->data->value)->toBe('hello world')
            ->not->toBe(0)
            ->not->toBe('0');
    });

    test('text value with numeric-like string is preserved', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->create([
            'name' => 'Numeric String Filter Test',
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
            'filters' => [
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'expressions' => [
                            [
                                'type' => 'field_expression',
                                'data' => [
                                    'field' => 'name',
                                    'operator' => 'equals',
                                    'value' => '12345',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        $fieldExpression = $report->filters[0]->data->expressions[0];
        expect($fieldExpression->data->value)->toBe('12345')
            ->not->toBe(12345);
    });
});
