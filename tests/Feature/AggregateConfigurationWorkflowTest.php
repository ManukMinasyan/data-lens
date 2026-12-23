<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('Aggregate Configuration Workflows', function () {

    test('aggregate validation works correctly when feature disabled', function () {
        config(['data-lens.features.aggregation.columns_enabled' => false]);

        $user = User::factory()->create();

        // Create report with aggregate columns that should be filtered out
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'posts.budget',
                    'label' => 'Sum of Budget',
                    'type' => ColumnType::MONEY->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                    'aggregateFunction' => AggregateFunction::SUM->value,
                    'relationship' => 'posts',
                ],
            ],
        ]);

        $report->refresh();

        // Should filter out aggregate column when feature is disabled
        expect($report->columns)->toHaveCount(1);
        expect($report->columns->first()->field)->toBe('name');
    });
});
