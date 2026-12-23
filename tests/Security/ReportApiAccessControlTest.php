<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Components\ApiAccessComponent;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

function createApiKeyReport(?string $plainApiKey = null): array
{
    $plainApiKey ??= Str::random(64);

    $report = CustomReport::factory()->createSimple([
        'api_uuid' => (string) Str::uuid(),
        'creator_id' => User::factory()->create()->id,
        'data_model' => User::class,
        'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $plainApiKey)),
    ]);

    return [$report, $plainApiKey];
}

beforeEach(function () {
    Route::middleware('api')->prefix('api/data-lens/reports')->group(function () {
        Route::get('{uuid}', [ReportController::class, 'show'])
            ->middleware([DataLensApiAuth::class]);
        Route::get('{uuid}/data', [ReportController::class, 'data'])
            ->middleware([DataLensApiAuth::class]);
    });

    config(['data-lens.api.ip_whitelist' => []]);
});

describe('Report API IP whitelist ordering', function () {
    test('blocked IPs receive 403 for both existing and missing report identifiers', function () {
        config(['data-lens.api.ip_whitelist' => ['192.168.1.100']]);

        [$report, $apiKey] = createApiKeyReport();

        $existing = $this->withHeader('X-API-Key', $apiKey)
            ->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data');
        $missing = $this->withHeader('X-API-Key', $apiKey)
            ->getJson('/api/data-lens/reports/' . Str::uuid() . '/data');

        $existing->assertStatus(403)->assertExactJson(['error' => 'Access denied']);
        $missing->assertStatus(403)->assertExactJson(['error' => 'Access denied']);
        expect($existing->getContent())->toBe($missing->getContent());
    });
});

describe('Report API key transport', function () {
    test('accepts the API key from the X-API-Key header', function () {
        [$report, $apiKey] = createApiKeyReport();

        $this->withHeader('X-API-Key', $apiKey)
            ->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data')
            ->assertStatus(200);
    });

    test('still accepts the deprecated api_key query parameter', function () {
        [$report, $apiKey] = createApiKeyReport();

        $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey)
            ->assertStatus(200);
    });

    test('keeps accepting query-string keys when a published config predates the setting', function () {
        config(['data-lens.api' => Arr::except(config('data-lens.api'), 'allow_query_string_api_key')]);

        [$report, $apiKey] = createApiKeyReport();

        expect(config()->has('data-lens.api.allow_query_string_api_key'))->toBeFalse();

        $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey)
            ->assertStatus(200);
    });

    test('rejects the api_key query parameter when query-string keys are disabled', function () {
        config(['data-lens.api.allow_query_string_api_key' => false]);

        [$report, $apiKey] = createApiKeyReport();

        $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey)
            ->assertStatus(401)
            ->assertExactJson(['error' => 'Invalid or missing API key']);

        $this->withHeader('X-API-Key', $apiKey)
            ->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data')
            ->assertStatus(200);
    });

    test('does not fall back to a valid query key when the X-API-Key header is invalid', function () {
        [$report, $apiKey] = createApiKeyReport();

        $this->withHeader('X-API-Key', 'wrong-key')
            ->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key=' . $apiKey)
            ->assertStatus(401)
            ->assertExactJson(['error' => 'Invalid or missing API key']);
    });

    test('rejects a non-string api_key query parameter instead of erroring', function () {
        [$report, $apiKey] = createApiKeyReport();

        $this->getJson('/api/data-lens/reports/' . $report->api_uuid . '/data?api_key[]=' . $apiKey)
            ->assertStatus(401)
            ->assertExactJson(['error' => 'Invalid or missing API key']);
    });

    test('usage examples send the API key as a header rather than a query parameter', function () {
        $example = ApiAccessComponent::getCurlExample('example-uuid', ApiAuthType::API_KEY->value);

        expect($example)->toContain('-H "X-API-Key: YOUR_API_KEY"')
            ->and($example)->not->toContain('api_key=');
    });

    test('the report edit form shows the header-based cURL example', function () {
        [$report] = createApiKeyReport();
        $report->update(['creator_id' => auth()->id()]);

        Livewire::test(EditCustomReport::class, ['record' => $report->id])
            ->assertSuccessful()
            ->assertSchemaStateSet([
                'curl_example' => 'curl -H "X-API-Key: YOUR_API_KEY" "' . ApiAccessComponent::getReportDataUrl($report->api_uuid) . '"',
            ])
            ->assertSee('Requires an API key sent in the X-API-Key header');
    });
});
