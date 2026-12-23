<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('Filter Expression Filtering - Core Functionality', function () {

    test('basic filter functionality works with feature flags disabled', function () {
        config(['data-lens.features.aggregation.filters_enabled' => false]);
        config(['data-lens.integrations.custom_fields' => false]);

        $user = User::factory()->create();

        // Create a report with empty filters to test the cast functionality
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'filters' => [],
        ]);

        $report->refresh();

        // Should work without errors and preserve empty filters
        expect($report->filters)->toHaveCount(0);
    });

    test('filter cast processes data without breaking existing functionality', function () {
        config(['data-lens.features.aggregation.filters_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => false]);

        $user = User::factory()->create();

        // Test that basic report creation still works
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Filter Cast Test',
        ]);

        expect($report->name)->toBe('Filter Cast Test');
        expect($report->data_model)->toBe(User::class);
        expect($report->filters)->not()->toBeNull();

        // Test that we can update the report
        $report->update(['name' => 'Updated Name']);
        expect($report->fresh()->name)->toBe('Updated Name');
    });
});
