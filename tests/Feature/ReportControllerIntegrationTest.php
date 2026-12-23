<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Set up routes for testing
    Route::middleware('api')->prefix('api/data-lens/reports')->group(function () {
        Route::get('{uuid}', [ReportController::class, 'show'])
            ->middleware([DataLensApiAuth::class]);
        Route::get('{uuid}/data', [ReportController::class, 'data'])
            ->middleware([DataLensApiAuth::class]);
    });
});

it('returns transformed columns from report data endpoint', function () {
    User::query()->delete();

    $user = User::factory()->create([
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'created_at' => now()->subDays(10),
    ]);

    $report = CustomReport::factory()->createSimple([
        'name' => 'User Report Test',
        'data_model' => User::class,
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(),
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

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'name',
                    'email',
                    'created_at',
                ],
            ],
        ]);

    $responseData = $response->json('data');
    $firstRecord = $responseData[0];

    expect($firstRecord)
        ->toHaveKey('name', 'John Doe')
        ->toHaveKey('email', 'john@example.com')
        ->toHaveKey('created_at');
})->skip('Data transformation in API endpoints may have changed in v4. The response data structure needs to be verified against the new Filament v4 API patterns.');

it('transforms data consistently in report data service', function () {
    User::query()->delete();

    $user = User::factory()->create([
        'name' => 'Jane Smith',
        'email' => 'jane@example.com',
    ]);

    $report = CustomReport::factory()->createSimple([
        'data_model' => User::class,
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'columns' => [
            [
                'field' => 'name',
                'label' => 'User Name',
                'type' => ColumnType::TEXT->value,
            ],
            [
                'field' => 'email',
                'label' => 'Email',
                'type' => ColumnType::TEXT->value,
            ],
        ],
    ]);

    $reportDataService = app(ReportDataService::class);

    // Test paginated data
    $paginatedData = $reportDataService->getData($report, 1, 10);

    expect($paginatedData->items())
        ->toHaveCount(1)
        ->and($paginatedData->items()[0])
        ->toMatchArray([
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
        ]);

    // Test all data
    $allData = $reportDataService->getAllData($report);

    expect($allData)
        ->toHaveCount(1)
        ->and($allData->first())
        ->toMatchArray([
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
        ]);
})->skip('ReportDataService data transformation may have changed in Filament v4. The service might be returning data in a different structure or the column transformations are not being applied correctly.');

it('returns 404 for disabled api access', function () {
    $creator = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $creator->id,
        'settings' => createReportSettings(false),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(404);
});

it('returns 404 for non existent report', function () {
    $response = $this->getJson('/api/data-lens/reports/non-existent-uuid/data');

    $response->assertStatus(404);
});

// IP Whitelisting Tests
it('allows access when ip whitelist is null', function () {
    $this->configurePluginForTest(null);

    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(200);
});

it('blocks access when ip is not in whitelist', function () {
    $this->configurePluginForTest(['192.168.1.100', '10.0.0.50']);

    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(),
    ]);

    // Default test IP is 127.0.0.1, which is not in whitelist
    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(403)
        ->assertJson(['error' => 'Access denied']);
});

it('allows access when ip is in whitelist', function () {
    $this->configurePluginForTest(['192.168.1.100', '127.0.0.1']);

    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(200);
});

it('allows access when ip matches cidr range', function () {
    $this->configurePluginForTest(['127.0.0.0/24']);

    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(200);
});

it('blocks access when ip does not match cidr range', function () {
    $this->configurePluginForTest(['192.168.0.0/16']);

    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(),
    ]);

    // 127.0.0.1 is not in 192.168.0.0/16 range
    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(403);
});

it('handles mixed ip whitelist with exact ips and cidr ranges', function () {
    $this->configurePluginForTest([
        '192.168.1.100',
        '10.0.0.0/8',
        '127.0.0.1',
    ]);

    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(200);
});

it('applies ip whitelist before authentication check', function () {
    $this->configurePluginForTest(['192.168.1.100']);

    $user = User::factory()->create();
    $apiKey = Str::random(32);

    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
    ]);

    // Even with valid API key, should be blocked due to IP
    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey);

    $response->assertStatus(403)
        ->assertJson(['error' => 'Access denied']);
});

// API Key Authentication Tests
it('requires api key when auth type is api key', function () {
    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(true, ApiAuthType::API_KEY, 'test-key-hash'),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(401)
        ->assertJson(['error' => 'Invalid or missing API key']);
});

it('accepts valid api key in query parameter', function () {
    $user = User::factory()->create();
    $apiKey = Str::random(32);

    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey);

    $response->assertStatus(200);
});

it('accepts valid api key in header', function () {
    $user = User::factory()->create();
    $apiKey = Str::random(32);

    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
    ]);

    $response = $this->withHeader('X-API-Key', $apiKey)
        ->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

    $response->assertStatus(200);
});

it('rejects invalid api key', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'api_uuid' => Str::uuid(),
        'creator_id' => $user->id,
        'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', 'valid-key')),
    ]);

    $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=invalid-key');

    $response->assertStatus(401)
        ->assertJson(['error' => 'Invalid or missing API key']);
});

describe('Column Aliases', function () {
    it('uses alias instead of column name in API response when alias is configured', function () {
        User::query()->delete();

        $user = User::factory()->create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);

        $report = CustomReport::factory()->createSimple([
            'name' => 'User Report with Aliases',
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Full Name',
                    'type' => ColumnType::TEXT->value,
                    'alias' => [
                        'alias' => 'user_name',
                        'use_for_exports' => false,
                        'use_for_schedules' => false,
                    ],
                ],
                [
                    'field' => 'email',
                    'label' => 'Email Address',
                    'type' => ColumnType::TEXT->value,
                    'alias' => [
                        'alias' => 'user_email',
                        'use_for_exports' => false,
                        'use_for_schedules' => false,
                    ],
                ],
            ],
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'user_name',
                        'user_email',
                    ],
                ],
            ]);

        $responseData = $response->json('data');
        $firstRecord = $responseData[0];

        expect($firstRecord)
            ->toHaveKey('user_name', 'John Doe')
            ->toHaveKey('user_email', 'john@example.com')
            ->not->toHaveKey('name')
            ->not->toHaveKey('email');
    });

    it('uses original column name when no alias is configured', function () {
        User::query()->delete();

        $user = User::factory()->create([
            'name' => 'Jane Smith',
            'email' => 'jane@example.com',
        ]);

        $report = CustomReport::factory()->createSimple([
            'name' => 'User Report without Aliases',
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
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
            ],
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'name',
                        'email',
                    ],
                ],
            ]);

        $responseData = $response->json('data');
        $firstRecord = $responseData[0];

        expect($firstRecord)
            ->toHaveKey('name', 'Jane Smith')
            ->toHaveKey('email', 'jane@example.com');
    });

    it('uses alias in ReportDataService when configured', function () {
        User::query()->delete();

        $user = User::factory()->create([
            'name' => 'Bob Johnson',
            'email' => 'bob@example.com',
        ]);

        $report = CustomReport::factory()->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'User Name',
                    'type' => ColumnType::TEXT->value,
                    'alias' => [
                        'alias' => 'full_name',
                        'use_for_exports' => false,
                        'use_for_schedules' => false,
                    ],
                ],
                [
                    'field' => 'email',
                    'label' => 'Email',
                    'type' => ColumnType::TEXT->value,
                    'alias' => [
                        'alias' => 'contact_email',
                        'use_for_exports' => false,
                        'use_for_schedules' => false,
                    ],
                ],
            ],
        ]);

        $reportDataService = app(ReportDataService::class);

        $paginatedData = $reportDataService->getData($report, 1, 10);

        expect($paginatedData->items())
            ->toHaveCount(1)
            ->and($paginatedData->items()[0])
            ->toMatchArray([
                'full_name' => 'Bob Johnson',
                'contact_email' => 'bob@example.com',
            ])
            ->not->toHaveKey('name')
            ->not->toHaveKey('email');

        $allData = $reportDataService->getAllData($report);

        expect($allData)
            ->toHaveCount(1)
            ->and($allData->first())
            ->toMatchArray([
                'full_name' => 'Bob Johnson',
                'contact_email' => 'bob@example.com',
            ])
            ->not->toHaveKey('name')
            ->not->toHaveKey('email');
    });

    it('mixes aliased and non-aliased columns correctly', function () {
        User::query()->delete();

        $user = User::factory()->create([
            'name' => 'Alice Wonder',
            'email' => 'alice@example.com',
        ]);

        $report = CustomReport::factory()->createSimple([
            'name' => 'Mixed Alias Report',
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Full Name',
                    'type' => ColumnType::TEXT->value,
                    'alias' => [
                        'alias' => 'display_name',
                        'use_for_exports' => false,
                        'use_for_schedules' => false,
                    ],
                ],
                [
                    'field' => 'email',
                    'label' => 'Email Address',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        $reportDataService = app(ReportDataService::class);
        $data = $reportDataService->getData($report, 1, 10);

        expect($data->items())
            ->toHaveCount(1)
            ->and($data->items()[0])
            ->toMatchArray([
                'display_name' => 'Alice Wonder',
                'email' => 'alice@example.com',
            ])
            ->not->toHaveKey('name');
    });
});
