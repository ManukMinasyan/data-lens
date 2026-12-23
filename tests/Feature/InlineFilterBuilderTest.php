<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('Inline Filter Builder', function () {

    test('can render edit page with inline filter builder', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Inline Filter Test',
            'filters' => [],
        ]);

        Livewire::test(EditCustomReport::class, ['record' => $report->id])
            ->assertSuccessful()
            ->assertSee('Inline Filter Test');
    });

    test('can add filter group via model', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Add Filter Group Test',
            'filters' => [],
        ]);

        expect($report->filters)->toHaveCount(0);

        $report->update([
            'filters' => [
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'expressions' => [],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        expect($report->filters)->toHaveCount(1);
        expect($report->filters[0]->type)->toBe('filter_group');
        expect($report->filters[0]->data->logicOperator->value)->toBe('and');
    });

    test('can add field condition via model', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Add Condition Test',
            'filters' => [],
        ]);

        $report->update([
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
                                    'operator' => 'contains',
                                    'value' => 'John',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        expect($report->filters)->toHaveCount(1);
        expect($report->filters[0]->data->expressions)->toHaveCount(1);
        expect($report->filters[0]->data->expressions[0]->type)->toBe('field_expression');
        expect($report->filters[0]->data->expressions[0]->data->field)->toBe('name');
        expect($report->filters[0]->data->expressions[0]->data->operator)->toBe('contains');
        expect($report->filters[0]->data->expressions[0]->data->value)->toBe('John');
    });

    test('can add multiple filter groups via model', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Multiple Groups Test',
            'filters' => [],
        ]);

        $report->update([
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
                                    'operator' => 'contains',
                                    'value' => 'John',
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'or',
                        'expressions' => [
                            [
                                'type' => 'field_expression',
                                'data' => [
                                    'field' => 'email',
                                    'operator' => 'contains',
                                    'value' => '@example.com',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        expect($report->filters)->toHaveCount(2);
        expect($report->filters[0]->data->logicOperator->value)->toBe('and');
        expect($report->filters[1]->data->logicOperator->value)->toBe('or');
    });

    test('filter data structures maintain integrity', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Data Integrity Test',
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
                                    'operator' => 'contains',
                                    'value' => 'Test',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        expect($report->filters)->toHaveCount(1);
        expect($report->filters[0]->data->expressions[0]->data->value)->toBe('Test');

        $report->update(['name' => 'Updated Name']);
        $report->refresh();

        expect($report->name)->toBe('Updated Name');
        expect($report->filters)->toHaveCount(1);
        expect($report->filters[0]->data->expressions[0]->data->value)->toBe('Test');
    });

    test('can delete filter condition via model update', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Delete Condition Test',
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
                                    'operator' => 'contains',
                                    'value' => 'John',
                                ],
                                'id' => 'condition-1',
                            ],
                            [
                                'type' => 'field_expression',
                                'data' => [
                                    'field' => 'email',
                                    'operator' => 'contains',
                                    'value' => 'example.com',
                                ],
                                'id' => 'condition-2',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();
        expect($report->filters[0]->data->expressions)->toHaveCount(2);

        $report->update([
            'filters' => [
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'expressions' => [
                            [
                                'type' => 'field_expression',
                                'data' => [
                                    'field' => 'email',
                                    'operator' => 'contains',
                                    'value' => 'example.com',
                                ],
                                'id' => 'condition-2',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $report->refresh();

        expect($report->filters[0]->data->expressions)->toHaveCount(1);
        expect($report->filters[0]->data->expressions[0]->data->field)->toBe('email');
        expect($report->filters[0]->data->expressions[0]->data->value)->toBe('example.com');
    });
});
