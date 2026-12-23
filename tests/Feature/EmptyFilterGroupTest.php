<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

it('handles reports saved with filter groups missing data key without throwing CannotCreateData', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'name' => 'Empty Filter Group Test',
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
    ]);

    DB::table('custom_reports')
        ->where('id', $report->id)
        ->update([
            'filters' => json_encode([
                [
                    'type' => 'filter_group',
                ],
            ]),
        ]);

    $report = $report->fresh();

    expect($report->filters)
        ->toHaveCount(1)
        ->and($report->filters->first()->data->logicOperator->value)
        ->toBe('and');
});

it('handles reports with filter groups containing empty expressions array', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'name' => 'Empty Expressions Test',
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
    ]);

    DB::table('custom_reports')
        ->where('id', $report->id)
        ->update([
            'filters' => json_encode([
                [
                    'type' => 'filter_group',
                    'data' => [
                        'expressions' => [],
                        'logic_operator' => 'and',
                    ],
                ],
            ]),
        ]);

    expect($report->fresh()->filters)
        ->not()->toBeNull()
        ->toHaveCount(1);
});

it('preserves valid filter groups when mixed with incomplete ones in database', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'name' => 'Mixed Filter Groups Test',
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
    ]);

    DB::table('custom_reports')
        ->where('id', $report->id)
        ->update([
            'filters' => json_encode([
                [
                    'type' => 'filter_group',
                ],
                [
                    'type' => 'filter_group',
                    'data' => [
                        'expressions' => [
                            [
                                'type' => 'field_expression',
                                'id' => 'test-id',
                                'data' => [
                                    'field' => 'email',
                                    'operator' => 'contains',
                                    'value' => 'example.com',
                                ],
                            ],
                        ],
                        'logic_operator' => 'and',
                    ],
                ],
            ]),
        ]);

    $report = $report->fresh();

    expect($report->filters)
        ->toHaveCount(2)
        ->and($report->filters->last()->data->expressions)
        ->toHaveCount(1);
});
