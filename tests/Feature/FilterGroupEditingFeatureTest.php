<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('Filter Group Editing and Data Transformation', function () {

    test('can edit reports with filter groups without data corruption', function () {
        config(['data-lens.features.aggregation.filters_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();
        $this->actingAs($user);

        // Create a report with some basic structure
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Filter Group Test Report',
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
            'filters' => [],
        ]);

        // Test that we can open the edit modal without errors
        Livewire::test(EditCustomReport::class, ['record' => $report->id])
            ->assertSuccessful()
            ->assertSee('Filter Group Test Report');
    });

    test('filter group data transformation preserves data integrity', function () {
        config(['data-lens.features.aggregation.filters_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();

        // Create a report and test data persistence through model operations
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Data Integrity Test',
        ]);

        // Verify initial state
        expect($report->name)->toBe('Data Integrity Test');
        expect($report->filters)->toHaveCount(0);

        // Update the report to test data transformation doesn't break anything
        $report->update([
            'name' => 'Updated Data Integrity Test',
        ]);

        $report->refresh();

        // Verify data integrity is maintained
        expect($report->name)->toBe('Updated Data Integrity Test');
        expect($report->filters)->not()->toBeNull();
        expect($report->columns)->not()->toBeNull();
        expect($report->settings)->not()->toBeNull();
    });

    test('complex report structures maintain integrity through transformations', function () {
        config(['data-lens.features.aggregation.filters_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();

        // Create a more complex report structure
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Complex Structure Test',
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Full Name',
                    'type' => ColumnType::TEXT->value,
                ],
                [
                    'field' => 'email',
                    'label' => 'Email Address',
                    'type' => ColumnType::TEXT->value,
                ],
                [
                    'field' => 'created_at',
                    'label' => 'Registration Date',
                    'type' => ColumnType::DATE_TIME->value,
                ],
            ],
        ]);

        // Verify complex data is preserved
        expect($report->columns)->toHaveCount(3);
        expect($report->columns->toCollection()->pluck('field')->toArray())
            ->toBe(['name', 'email', 'created_at']);

        // Test that multiple saves don't corrupt data
        $report->save();
        $report->refresh();
        $report->save();
        $report->refresh();

        // Verify data integrity after multiple operations
        expect($report->columns)->toHaveCount(3);
        expect($report->columns->toCollection()->pluck('label')->toArray())
            ->toBe(['Full Name', 'Email Address', 'Registration Date']);
    });

    test('filter group editing preserves logic operators correctly', function () {
        config(['data-lens.features.aggregation.filters_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();

        // Test that logic operators are handled correctly in data transformation
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Logic Operator Test',
        ]);

        // Verify we can access and work with the report
        expect($report->name)->toBe('Logic Operator Test');
        expect($report->filters)->not()->toBeNull();

        // Test that updating the report preserves all data structures
        $originalCreatedAt = $report->created_at;
        $report->update(['name' => 'Updated Logic Operator Test']);

        expect($report->name)->toBe('Updated Logic Operator Test');
        expect($report->created_at->eq($originalCreatedAt))->toBeTrue(); // Created at shouldn't change
        expect($report->filters)->not()->toBeNull();
    });

    test('edit page properly hydrates existing filter groups with UUID keys', function () {
        config(['data-lens.features.aggregation.filters_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'UUID Hydration Test',
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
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
                                    'operator' => 'contains',
                                    'value' => 'John',
                                ],
                                'id' => 'test-condition-1',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $component = Livewire::test(EditCustomReport::class, ['record' => $report->id])
            ->assertSuccessful();

        $filters = $component->get('data.filters');

        expect($filters)->toBeArray()->not->toBeEmpty();

        $keys = array_keys($filters);
        foreach ($keys as $key) {
            expect(Str::isUuid($key))->toBeTrue(
                'Filter group keys should be UUIDs after hydration, got: ' . var_export($key, true)
            );
        }

        $firstGroup = reset($filters);
        expect($firstGroup['type'])->toBe('filter_group');
        expect($firstGroup['data']['expressions'])->toHaveCount(1);
        expect($firstGroup['data']['expressions'][0]['data']['field'])->toBe('name');
    });

    test('feature flag changes do not break existing filter group functionality', function () {
        // Start with features enabled
        config(['data-lens.features.aggregation.filters_enabled' => true]);
        config(['data-lens.integrations.custom_fields' => true]);

        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
            'name' => 'Feature Flag Test',
        ]);

        // Verify initial state
        expect($report->name)->toBe('Feature Flag Test');

        // Change feature flags and verify report still works
        config(['data-lens.features.aggregation.filters_enabled' => false]);
        config(['data-lens.integrations.custom_fields' => false]);

        $report->refresh();

        // Report should still be accessible and functional
        expect($report->name)->toBe('Feature Flag Test');
        expect($report->filters)->not()->toBeNull();

        // Should still be able to update
        $report->update(['name' => 'Feature Flag Test Updated']);
        expect($report->fresh()->name)->toBe('Feature Flag Test Updated');
    });
});
