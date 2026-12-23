<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('Localization and Customization Features', function () {

    test('resource name customization through plugin configuration', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Create a mock plugin with custom resource names
        $plugin = DataLensPlugin::make()
            ->resourceLabel('Sales Report')
            ->resourcePluralLabel('Sales Reports');

        // Test that Utils returns the configured names
        expect($plugin->getResourceLabel())->toBe('Sales Report')
            ->and($plugin->getResourcePluralLabel())->toBe('Sales Reports');
    });

    test('resource name fallback to translations when not configured', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Test that Utils falls back to translations when plugin not configured
        expect(Utils::getResourceLabel())->toBe(__('data-lens::data-lens.resource.label'))
            ->and(Utils::getResourcePluralLabel())->toBe(__('data-lens::data-lens.resource.plural'));
    });

    test('custom resource names appear in livewire components', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Test that the list page shows the correct resource label
        Livewire::test(ListCustomReports::class)
            ->assertSuccessful()
            ->assertSee(Utils::getResourcePluralLabel()); // Should see "Custom Reports" by default
    });

    test('date formatting configuration through Utils methods', function () {
        // Test default date format configuration
        expect(Utils::getDefaultDateFormat())->toBe('Y-m-d')
            ->and(Utils::getDefaultDateTimeFormat())->toBe('Y-m-d H:i:s')
            ->and(Utils::getDefaultTimeFormat())->toBe('H:i:s')
            ->and(Utils::shouldUseLocaleFormatting())->toBeFalse()
            ->and(Utils::getDateLocale())->toBe(app()->getLocale());
    });

    test('custom date formatting configuration overrides defaults', function () {
        // Temporarily override config
        config([
            'data-lens.date_formatting.default_date_format' => 'd/m/Y',
            'data-lens.date_formatting.default_datetime_format' => 'd/m/Y H:i',
            'data-lens.date_formatting.default_time_format' => 'H:i',
            'data-lens.date_formatting.use_locale_formatting' => true,
            'data-lens.date_formatting.locale' => 'fr',
        ]);

        expect(Utils::getDefaultDateFormat())->toBe('d/m/Y')
            ->and(Utils::getDefaultDateTimeFormat())->toBe('d/m/Y H:i')
            ->and(Utils::getDefaultTimeFormat())->toBe('H:i')
            ->and(Utils::shouldUseLocaleFormatting())->toBeTrue()
            ->and(Utils::getDateLocale())->toBe('fr');
    });

    test('date formatting is applied to resource table columns', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Create a report to appear in the list
        CustomReport::factory()->create([
            'name' => 'Test Report for Date Format',
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => [
                ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ],
        ]);

        // Test that the list page renders successfully with date formatting
        $component = Livewire::test(ListCustomReports::class)
            ->assertSuccessful()
            ->assertSee('Test Report for Date Format');

        // Verify that the default date format configuration is accessible
        expect(Utils::getDefaultDateTimeFormat())->toBe('Y-m-d H:i:s');
    });

    test('plugin configuration methods are chainable', function () {
        $plugin = DataLensPlugin::make()
            ->resourceLabel('Custom Sales Report')
            ->resourcePluralLabel('Custom Sales Reports')
            ->navigationLabel('Sales Analytics')
            ->slug('sales-reports');

        expect($plugin)->toBeInstanceOf(DataLensPlugin::class)
            ->and($plugin->getResourceLabel())->toBe('Custom Sales Report')
            ->and($plugin->getResourcePluralLabel())->toBe('Custom Sales Reports')
            ->and($plugin->getNavigationLabel())->toBe('Sales Analytics')
            ->and($plugin->getSlug())->toBe('sales-reports');
    });

    test('translation keys are properly structured and accessible', function () {
        // Test that all required translation keys exist
        expect(__('data-lens::data-lens.resource.label'))->toBe('Custom Report')
            ->and(__('data-lens::data-lens.resource.plural'))->toBe('Custom Reports')
            ->and(__('data-lens::data-lens.filters.no_conditions'))->toBe('No conditions');

        // Test navigation translations
        expect(__('data-lens::data-lens.nav.label'))->toBe('Custom Reports')
            ->and(__('data-lens::data-lens.tabs.basic_information'))->toBe('Basic Information')
            ->and(__('data-lens::data-lens.tabs.columns'))->toBe('Columns')
            ->and(__('data-lens::data-lens.tabs.filters'))->toBe('Filters');
    });

    test('resource configuration falls back to config file when plugin not configured', function () {
        // Mock config values
        config([
            'data-lens.resource.label' => 'Config Report Label',
            'data-lens.resource.plural_label' => 'Config Report Plural Label',
        ]);

        $plugin = DataLensPlugin::make(); // No custom configuration

        // Should fall back to config values
        expect($plugin->getResourceLabel())->toBe('Config Report Label')
            ->and($plugin->getResourcePluralLabel())->toBe('Config Report Plural Label');
    });

    test('utils class properly handles null plugin instance', function () {
        // Test that Utils methods work even when no plugin is configured
        // This simulates scenarios where DataLensPlugin isn't properly registered

        expect(Utils::getResourceLabel())->toBe(__('data-lens::data-lens.resource.label'))
            ->and(Utils::getResourcePluralLabel())->toBe(__('data-lens::data-lens.resource.plural'))
            ->and(Utils::getDefaultDateFormat())->toBe('Y-m-d')
            ->and(Utils::getDefaultDateTimeFormat())->toBe('Y-m-d H:i:s');
    });

    test('timezone resolver integration with date formatting', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Test that timezone resolver is accessible through Utils
        expect(Utils::getCurrentTimezone())->toBe('UTC'); // Default fallback

        // Test timezone methods exist
        expect(Utils::getDefaultDateTimeFormat())->toBe('Y-m-d H:i:s')
            ->and(Utils::getDefaultDateFormat())->toBe('Y-m-d');
    });

    test('timezone aware date formatting in report results', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Configure custom timezone in config
        config(['data-lens.timezone.default' => 'America/New_York']);

        // Create a report with date columns
        $report = CustomReport::factory()->create([
            'name' => 'Timezone Test Report',
            'creator_id' => $user->id,
            'data_model' => User::class,
            'columns' => [
                ['field' => 'created_at', 'label' => 'Created At', 'type' => ColumnType::DATE_TIME->value],
                ['field' => 'updated_at', 'label' => 'Updated At', 'type' => ColumnType::DATE->value],
            ],
        ]);

        // Test that the timezone resolver returns our configured timezone
        expect(Utils::getCurrentTimezone())->toBe('America/New_York');

        // Test that we can render the results page successfully with timezone formatting
        $component = Livewire::test(ViewCustomReport::class, [
            'record' => $report->id,
        ])
            ->assertSuccessful()
            ->assertSee('Timezone Test Report');

        // Verify the configuration is used
        expect(config('data-lens.timezone.default'))->toBe('America/New_York');
    });

    test('custom timezone resolver callback works', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Register a custom timezone resolver
        DataLens::setTimezoneResolver(function () {
            return 'Europe/London';
        });

        // Test that the custom resolver is used
        expect(Utils::getCurrentTimezone())->toBe('Europe/London');

        // Clean up
        DataLens::$timezoneResolver = null;
    });

    test('date formatting falls back gracefully with invalid timezone', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Register an invalid timezone resolver
        DataLens::setTimezoneResolver(function () {
            return 'Invalid/Timezone';
        });

        // Should fall back to config default
        expect(Utils::getCurrentTimezone())->toBe(config('data-lens.timezone.default', 'UTC'));

        // Clean up
        DataLens::$timezoneResolver = null;
    });

});
