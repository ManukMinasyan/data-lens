<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('Column Filtering Based on Feature Flags', function () {

    test('filters out aggregate columns when aggregate feature is disabled', function () {
        // Disable aggregate columns globally
        config(['data-lens.features.aggregation.columns_enabled' => false]);

        $user = User::factory()->create();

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
                    'field' => 'posts.title',
                    'label' => 'Count of Posts',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                    'aggregateFunction' => AggregateFunction::COUNT->value,
                    'relationship' => 'posts',
                ],
                [
                    'field' => 'email',
                    'label' => 'Email',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
            ],
        ]);

        $report->refresh();

        // Should only have non-aggregate columns
        expect($report->columns)->toHaveCount(2);
        expect($report->columns->toCollection()->pluck('field')->toArray())->toBe(['name', 'email']);
    });

    test('includes aggregate columns when aggregate feature is enabled', function () {
        // Enable aggregate columns globally
        config(['data-lens.features.aggregation.columns_enabled' => true]);

        $user = User::factory()->create();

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
                    'field' => 'posts.title',
                    'label' => 'Count of Posts',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                    'aggregateFunction' => AggregateFunction::COUNT->value,
                    'relationship' => 'posts',
                ],
            ],
        ]);

        $report->refresh();

        // Should include all columns including aggregate
        expect($report->columns)->toHaveCount(2);
        expect($report->columns->toCollection()->pluck('field')->toArray())->toBe(['name', 'posts.title']);

        // Verify aggregate column properties are preserved
        $aggregateColumn = $report->columns->toCollection()->where('field', 'posts.title')->first();
        expect($aggregateColumn->classification)->toBe(ColumnClassification::AGGREGATE);
        expect($aggregateColumn->aggregateFunction)->toBe(AggregateFunction::COUNT);
    });

    test('filters columns with aggregate function but no classification when aggregates disabled', function () {
        config(['data-lens.features.aggregation.columns_enabled' => false]);

        $user = User::factory()->create();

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
                    // Column with aggregate function but SIMPLE classification
                    'field' => 'posts.budget',
                    'label' => 'Average Budget',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                    'aggregateFunction' => AggregateFunction::AVG->value,
                    'relationship' => 'posts',
                ],
            ],
        ]);

        $report->refresh();

        // Should filter out column with aggregate function
        expect($report->columns)->toHaveCount(1);
        expect($report->columns->first()->field)->toBe('name');
    });

    test('filters out custom field columns when custom fields integration is disabled', function () {
        config(['data-lens.integrations.custom_fields' => false]);
        config(['data-lens.features.aggregation.columns_enabled' => true]);

        $user = User::factory()->create();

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
                    'field' => 'custom_fields::department',
                    'label' => 'Department',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'custom_fields::employee_id',
                    'label' => 'Employee ID',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'email',
                    'label' => 'Email',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
            ],
        ]);

        $report->refresh();

        // Should filter out custom field columns
        expect($report->columns)->toHaveCount(2);
        expect($report->columns->toCollection()->pluck('field')->toArray())->toBe(['name', 'email']);
    });

    test('complex filtering scenario with both aggregate and custom field filtering', function () {
        config(['data-lens.features.aggregation.columns_enabled' => false]);
        config(['data-lens.integrations.custom_fields' => false]);

        $user = User::factory()->create();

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
                    // Aggregate column - should be filtered
                    'field' => 'posts.title',
                    'label' => 'Count of Posts',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                    'aggregateFunction' => AggregateFunction::COUNT->value,
                ],
                [
                    // Custom field - should be filtered
                    'field' => 'custom_fields::department',
                    'label' => 'Department',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'email',
                    'label' => 'Email',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    // Another aggregate column - should be filtered
                    'field' => 'orders.total',
                    'label' => 'Sum of Orders',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                    'aggregateFunction' => AggregateFunction::SUM->value,
                ],
                [
                    'field' => 'created_at',
                    'label' => 'Created Date',
                    'type' => ColumnType::DATE_TIME->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
            ],
        ]);

        $report->refresh();

        // Should only have simple, non-custom field columns
        expect($report->columns)->toHaveCount(3);
        expect($report->columns->toCollection()->pluck('field')->toArray())->toBe(['name', 'email', 'created_at']);
    });

    test('preserves all columns when both features are enabled', function () {
        config(['data-lens.features.aggregation.columns_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();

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
                    'field' => 'posts.title',
                    'label' => 'Count of Posts',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                    'aggregateFunction' => AggregateFunction::COUNT->value,
                ],
                [
                    'field' => 'custom_fields::department',
                    'label' => 'Department',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'email',
                    'label' => 'Email',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
            ],
        ]);

        $report->refresh();

        // Should preserve all columns
        expect($report->columns)->toHaveCount(4);
        expect($report->columns->toCollection()->pluck('field')->toArray())->toBe([
            'name',
            'posts.title',
            'custom_fields::department',
            'email',
        ]);
    });

    test('edge case: column with both aggregate classification and custom field', function () {
        config(['data-lens.features.aggregation.columns_enabled' => false]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();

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
                    // This is a theoretical edge case - custom field with aggregate
                    'field' => 'custom_fields::total_score',
                    'label' => 'Sum of Custom Score',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                    'aggregateFunction' => AggregateFunction::SUM->value,
                ],
            ],
        ]);

        $report->refresh();

        // Aggregate filter should take precedence (aggregate disabled = filtered out)
        expect($report->columns)->toHaveCount(1);
        expect($report->columns->first()->field)->toBe('name');
    });

    test('validates original column data integrity is preserved', function () {
        config(['data-lens.features.aggregation.columns_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();

        $originalColumns = [
            [
                'field' => 'name',
                'label' => 'Full Name',
                'type' => ColumnType::TEXT->value,
                'classification' => ColumnClassification::SIMPLE->value,
                'settings' => ['truncate' => 50],
            ],
            [
                'field' => 'posts.budget',
                'label' => 'Average Post Budget',
                'type' => ColumnType::MONEY->value,
                'classification' => ColumnClassification::AGGREGATE->value,
                'aggregateFunction' => AggregateFunction::AVG->value,
                'relationship' => 'posts',
                'settings' => ['currency' => 'USD'],
            ],
        ];

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => $originalColumns,
        ]);

        $report->refresh();

        // Verify all original properties are preserved
        expect($report->columns)->toHaveCount(2);

        $nameColumn = $report->columns->toCollection()->where('field', 'name')->first();
        expect($nameColumn->label)->toBe('Full Name');
        expect($nameColumn->type)->toBe(ColumnType::TEXT);
        // Settings are cast to ColumnSettingsData object, just verify core properties exist
        expect($nameColumn->settings)->not()->toBeNull();

        $aggregateColumn = $report->columns->toCollection()->where('field', 'posts.budget')->first();
        expect($aggregateColumn->label)->toBe('Average Post Budget');
        expect($aggregateColumn->type)->toBe(ColumnType::MONEY);
        expect($aggregateColumn->classification)->toBe(ColumnClassification::AGGREGATE);
        expect($aggregateColumn->aggregateFunction)->toBe(AggregateFunction::AVG);
        expect($aggregateColumn->relationship)->toBe('posts');
        expect($aggregateColumn->settings)->not()->toBeNull();
    });
});
