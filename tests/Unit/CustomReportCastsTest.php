<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

it('correctly filters out custom fields from columns when integration is disabled', function () {
    config(['data-lens.integrations.custom_fields' => false]);

    $user = User::factory()->create();

    // Create a report with columns including a custom field
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            [
                'field' => 'name',
                'label' => 'Name',
                'type' => ColumnType::TEXT->value,
            ],
            [
                'field' => 'custom_fields::custom_field_123',
                'label' => 'Custom Field',
                'type' => ColumnType::TEXT->value,
            ],
            [
                'field' => 'email',
                'label' => 'Email',
                'type' => ColumnType::TEXT->value,
            ],
        ],
    ]);

    // Refresh to get casted data
    $report->refresh();

    // Should only have 2 columns (custom field filtered out)
    expect($report->columns)->toHaveCount(2);
    expect($report->columns->toCollection()->pluck('field')->toArray())->toBe(['name', 'email']);
});

it('keeps custom fields in columns when integration is enabled', function () {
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
            ],
            [
                'field' => 'custom_fields::custom_field_123',
                'label' => 'Custom Field',
                'type' => ColumnType::TEXT->value,
            ],
        ],
    ]);

    $report->refresh();

    // Should have all columns including custom field
    expect($report->columns)->toHaveCount(2);
    expect($report->columns->toCollection()->pluck('field')->toArray())->toBe(['name', 'custom_fields::custom_field_123']);
});

it('verifies that column and filter casts maintain original functionality', function () {
    config(['data-lens.integrations.custom_fields' => false]);

    $user = User::factory()->create();

    // Test with a variety of column types
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            [
                'field' => 'name',
                'label' => 'Name',
                'type' => ColumnType::TEXT->value,
            ],
            [
                'field' => 'email',
                'label' => 'Email',
                'type' => ColumnType::TEXT->value,
            ],
            [
                'field' => 'created_at',
                'label' => 'Created',
                'type' => ColumnType::DATE_TIME->value,
            ],
            [
                'field' => 'custom_fields::test_field',
                'label' => 'Test Custom Field',
                'type' => ColumnType::TEXT->value,
            ],
        ],
    ]);

    $report->refresh();

    // Custom field should be filtered out
    expect($report->columns)->toHaveCount(3);

    // Verify columns maintain all their properties
    $nameColumn = $report->columns->first();
    expect($nameColumn->field)->toBe('name');
    expect($nameColumn->label)->toBe('Name');
    expect($nameColumn->type)->toBe(ColumnType::TEXT);
});

it('filters out columns missing required field parameter', function () {
    $user = User::factory()->create();

    // Create a report with invalid column data directly in database
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            [
                'field' => 'name',
                'label' => 'Name',
                'type' => ColumnType::TEXT->value,
            ],
            [
                'field' => 'email',
                'label' => 'Email',
                'type' => ColumnType::TEXT->value,
            ],
        ],
    ]);

    // Directly update the database to simulate corrupted data
    DB::table('custom_reports')
        ->where('id', $report->id)
        ->update([
            'columns' => json_encode([
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => 'text',
                ],
                [
                    'label' => 'Invalid Column',
                    'type' => 'text',
                    'classification' => 'calculated',
                ],
                [
                    'field' => 'email',
                    'label' => 'Email',
                    'type' => 'text',
                ],
            ]),
        ]);

    // Refresh to load from database
    $report = $report->fresh();

    // All 3 columns should load - calculated columns without a field get a deterministic field name generated
    expect($report->columns)->toHaveCount(3);
    $fields = $report->columns->toCollection()->pluck('field')->toArray();
    expect($fields[0])->toBe('name');
    expect($fields[1])->toStartWith('calc_'); // Deterministic field name for calculated column
    expect($fields[2])->toBe('email');
});

it('successfully replicates reports with filtered invalid columns', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            [
                'field' => 'name',
                'label' => 'Name',
                'type' => ColumnType::TEXT->value,
            ],
        ],
    ]);

    // Simulate corrupted data
    DB::table('custom_reports')
        ->where('id', $report->id)
        ->update([
            'columns' => json_encode([
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => 'text',
                ],
                [
                    'label' => 'Invalid Calculated Field',
                    'type' => 'badge',
                    'classification' => 'calculated',
                ],
            ]),
        ]);

    $report = $report->fresh();

    // Test replication works without errors
    $replica = $report->replicate(['id', 'api_uuid', 'created_at', 'updated_at']);
    $replica->name = 'Replicated Report';
    $replica->save();

    expect($replica->id)->not->toBe($report->id);
    // Both columns should be replicated - calculated columns without a field get a deterministic field name
    expect($replica->columns)->toHaveCount(2);
    expect($replica->columns->first()->field)->toBe('name');
    expect($replica->columns->last()->field)->toStartWith('calc_');
});
