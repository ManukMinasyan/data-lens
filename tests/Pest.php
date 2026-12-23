<?php

use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class)->in('Feature');
uses(TestCase::class)->in('Unit');
uses(TestCase::class)->in('Browser');

// Pest skips Laravel's parallel setup for Testbench packages, so every worker
// would share one database.
if (isset($_SERVER['TEST_TOKEN'])) {
    $_SERVER['LARAVEL_PARALLEL_TESTING'] = 1;
}

// pest-plugin-browser clears old screenshots with rmdir() on two subfolders that
// may not exist. PHPUnit reports that warning and failOnWarning fails a green run.
if (is_dir($screenshots = __DIR__ . '/Browser/Screenshots')) {
    foreach (['Sliders', 'ImageDiffView'] as $folder) {
        is_dir("{$screenshots}/{$folder}") || mkdir("{$screenshots}/{$folder}");
    }
}

// Configure browser testing with longer timeout
pest()->browser()->timeout(5000);

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
|
| Here you may define any helper functions that are used across multiple
| test files. These functions will be automatically loaded by Pest.
|
*/

function createReportSettings($apiEnabled = true, $authType = ApiAuthType::NONE, $apiKey = null): array
{
    return [
        'filters' => [
            'global_logic_operator' => 'or',
        ],
        'api' => [
            'enabled' => $apiEnabled,
            'authType' => $authType->value,
            'apiKey' => $apiKey,
        ],
    ];
}

/**
 * Builds a report over the Order fixture model plus $count Order rows.
 *
 * @return array{0: CustomReport, 1: array<int, int|string>}
 */
function seedReportWithRows(int $count): array
{
    $report = CustomReport::factory()->createSimple([
        'creator_id' => auth()->id(),
        'data_model' => Order::class,
        'columns' => [
            ['field' => 'status', 'label' => 'Status', 'type' => ColumnType::TEXT->value],
        ],
    ]);

    $ids = Order::factory()
        ->count($count)
        ->create()
        ->sortBy('id')
        ->values()
        ->pluck('id')
        ->all();

    return [$report, $ids];
}

/**
 * Same as seedReportWithRows(), but the report's columns include one that
 * traverses the Order -> User relationship, so eager loading matters.
 *
 * @return array{0: CustomReport, 1: array<int, int|string>}
 */
function seedReportWithRelationshipColumn(int $count): array
{
    $report = CustomReport::factory()->createSimple([
        'creator_id' => auth()->id(),
        'data_model' => Order::class,
        'columns' => [
            ['field' => 'status', 'label' => 'Status', 'type' => ColumnType::TEXT->value],
            ['field' => 'name', 'label' => 'Customer Name', 'type' => ColumnType::TEXT->value, 'relationship' => 'user'],
        ],
    ]);

    $ids = Order::factory()
        ->count($count)
        ->create()
        ->sortBy('id')
        ->values()
        ->pluck('id')
        ->all();

    return [$report, $ids];
}

function makeTestUser(): User
{
    return User::factory()->create();
}
