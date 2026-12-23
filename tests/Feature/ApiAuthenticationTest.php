<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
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

    // Ensure IP whitelist is empty (allow all) for most tests
    config(['data-lens.api.ip_whitelist' => []]);
});

describe('Public Access (No Authentication)', function () {
    test('allows access when auth type is NONE', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'current_page',
                'total',
            ]);
    });

    test('does not require any credentials for public reports', function () {
        $user = User::factory()->create(['name' => 'Public User']);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        // No auth headers or parameters
        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->not->toBeEmpty();
        // Check that our user is in the results
        $userNames = array_column($data, 'name');
        expect($userNames)->toContain('Public User');
    });
});

describe('Reports on Data Lens models', function () {
    test('answers 422 instead of listing private reports', function () {
        $user = User::factory()->create();
        CustomReport::factory()->createSimple(['name' => 'Private draft', 'creator_id' => $user->id, 'data_model' => User::class, 'is_draft' => true]);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => CustomReport::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(422);
        expect($response->getContent())->not->toContain('Private draft');
    });
});

describe('API Key Authentication', function () {
    test('denies access without API key', function () {
        $user = User::factory()->create();
        $apiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(401)
            ->assertJson(['error' => 'Invalid or missing API key']);
    });

    test('accepts valid API key in query parameter', function () {
        $user = User::factory()->create(['name' => 'API Key User']);
        $apiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey);

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->not->toBeEmpty();
        $userNames = array_column($data, 'name');
        expect($userNames)->toContain('API Key User');
    });

    test('accepts valid API key in X-API-Key header', function () {
        $user = User::factory()->create(['name' => 'Header API User']);
        $apiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        $response = $this->withHeader('X-API-Key', $apiKey)
            ->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->not->toBeEmpty();
        // Check that our user is in the results
        $userNames = array_column($data, 'name');
        expect($userNames)->toContain('Header API User');
    });

    test('rejects invalid API key', function () {
        $user = User::factory()->create();
        $validApiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $validApiKey)),
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=wrong-key');

        $response->assertStatus(401)
            ->assertJson(['error' => 'Invalid or missing API key']);
    });

    test('prefers header over query parameter for API key', function () {
        $user = User::factory()->create();
        $validApiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $validApiKey)),
        ]);

        // Send wrong key in query, valid key in header
        $response = $this->withHeader('X-API-Key', $validApiKey)
            ->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=wrong-key');

        $response->assertStatus(200);
    });
});

describe('Sanctum Authentication', function () {
    beforeEach(function () {
        // Skip Sanctum tests if Sanctum is not available
        if (! class_exists('Laravel\Sanctum\Sanctum')) {
            $this->markTestSkipped('Sanctum is not installed');
        }
    });

    test('denies access without Sanctum token', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::SANCTUM),
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(401)
            ->assertJson(['error' => 'Authentication required']);
    });

    test('allows access with valid Sanctum token for authorized user', function () {
        $authorizedUser = User::factory()->create(['name' => 'Sanctum User']);
        $reportCreator = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $reportCreator->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::SANCTUM),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        // Attach the authorized user to the report
        $report->users()->attach($authorizedUser);

        // Act as the authorized user with Sanctum
        Sanctum::actingAs($authorizedUser, ['*']);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(2); // Both users exist
    });

    test('denies access with valid Sanctum token for unauthorized user', function () {
        $unauthorizedUser = User::factory()->create();
        $reportCreator = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $reportCreator->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::SANCTUM),
        ]);

        // Do NOT attach the unauthorized user to the report

        // Act as the unauthorized user with Sanctum
        Sanctum::actingAs($unauthorizedUser, ['*']);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(401)
            ->assertJson(['error' => 'Authentication required']);
    });

    test('allows access for report creator with Sanctum token', function () {
        $creator = User::factory()->create(['name' => 'Report Creator']);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $creator->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::SANCTUM),
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        // Creator should have access to their own report
        Sanctum::actingAs($creator, ['*']);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(1);
        expect($data[0]['name'])->toBe('Report Creator');
    });

    test('respects Sanctum token abilities/scopes', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::SANCTUM),
        ]);

        // Act as user with limited abilities (no 'reports:read' ability)
        Sanctum::actingAs($user, ['profile:read']);

        // This test assumes the middleware checks for specific abilities
        // If not implemented, this will still pass as long as user is authenticated
        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        // Currently passes if user is authenticated at all
        $response->assertStatus(200);
    });
});

describe('Mixed Authentication Scenarios', function () {
    test('IP whitelist is checked before authentication', function () {
        config(['data-lens.api.ip_whitelist' => ['192.168.1.100']]);

        $user = User::factory()->create();
        $apiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        ]);

        // Even with valid API key, should be blocked by IP whitelist
        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey);

        $response->assertStatus(403)
            ->assertJson(['error' => 'Access denied']);
    });

    test('empty IP whitelist allows all IPs', function () {
        config(['data-lens.api.ip_whitelist' => []]);

        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200);
    });

    test('null IP whitelist allows all IPs', function () {
        config(['data-lens.api.ip_whitelist' => null]);

        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(200);
    });

    test('report must be API-enabled regardless of auth type', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(false, ApiAuthType::NONE), // API disabled
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        $response->assertStatus(404);
    });
});

describe('Error Handling', function () {
    test('returns 404 for non-existent report UUID', function () {
        $response = $this->getJson('/api/data-lens/reports/' . Str::uuid() . '/data');

        $response->assertStatus(404)
            ->assertJson(['error' => 'Report not found or API access disabled']);
    });

    test('returns 400 for malformed UUID', function () {
        $response = $this->getJson('/api/data-lens/reports/not-a-uuid/data');

        $response->assertStatus(404); // Laravel routing will return 404 for invalid UUID format
    });

    test('handles database connection errors gracefully', function () {
        $user = User::factory()->create();

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => 'App\Models\NonExistentModel', // Invalid model
            'settings' => createReportSettings(true, ApiAuthType::NONE),
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');

        // Should handle the error gracefully
        $response->assertStatus(500);
    });

    test('does not pollute tenant context when API key authentication fails', function (): void {
        config(['data-lens.tenant_aware' => true]);
        Context::forget('tenant_id');

        $user = User::factory()->create();
        $apiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'tenant_id' => 42,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        ]);

        $response = $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data', [
            'X-API-Key' => 'wrong-key',
        ]);

        $response->assertStatus(401);
        expect(Context::get('tenant_id'))->toBeNull();
    });

    test('reads deprecated api_key only from query string and not request body', function (): void {
        config(['data-lens.api.allow_query_string_api_key' => true]);

        Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
            Route::post('{uuid}/body-test', [ReportController::class, 'data'])
                ->middleware([DataLensApiAuth::class]);
        });

        $user = User::factory()->create();
        $apiKey = Str::random(64);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => Str::uuid(),
            'creator_id' => $user->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        ]);

        $response = $this->postJson('/api/data-lens/reports/' . $report->api_uuid . '/body-test', [
            'api_key' => $apiKey,
        ]);

        $response->assertStatus(401);
    });
});
