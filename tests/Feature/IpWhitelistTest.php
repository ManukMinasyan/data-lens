<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function () {
    Route::get('/test-route/{uuid}', function () {
        return response()->json(['success' => true]);
    })->middleware(DataLensApiAuth::class);
});

describe('IP Whitelist Middleware', function () {
    it('allows access when whitelist is null', function () {
        $this->configurePluginForTest(null);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => $uuid = Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
        ]);

        $response = $this->get("/test-route/$uuid");
        expect($response->status())->toBe(200);
    });

    it('blocks access when IP not in whitelist', function () {
        $this->configurePluginForTest(['192.168.1.100']);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => $uuid = Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
        ]);

        $response = $this->get("/test-route/$uuid");
        expect($response->status())->toBe(403);
        expect($response->json('error'))->toBe('Access denied');
    });

    it('allows access when IP matches exact whitelist entry', function () {
        // Get the IP that the test client uses
        $testIp = '127.0.0.1';
        $this->configurePluginForTest([$testIp, '192.168.1.100']);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => $uuid = Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
        ]);

        $response = $this->get("/test-route/$uuid");
        expect($response->status())->toBe(200);
    });

    it('allows access when IP matches CIDR range', function () {
        $this->configurePluginForTest(['127.0.0.0/8']);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => $uuid = Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
        ]);

        $response = $this->get("/test-route/$uuid");
        expect($response->status())->toBe(200);
    });

    it('handles IPv4 CIDR ranges correctly', function () {
        $testCases = [
            ['range' => '127.0.0.0/8', 'shouldAllow' => true],
            ['range' => '192.168.0.0/16', 'shouldAllow' => false],
            ['range' => '10.0.0.0/8', 'shouldAllow' => false],
            ['range' => '0.0.0.0/0', 'shouldAllow' => true], // Allow all
        ];

        $user = User::factory()->create();

        foreach ($testCases as $testCase) {
            $this->configurePluginForTest([$testCase['range']]);

            $report = CustomReport::factory()->createSimple([
                'api_uuid' => $uuid = Str::uuid(),
                'creator_id' => $user->id,
                'settings' => createReportSettings(),
            ]);

            $response = $this->get("/test-route/$uuid");
            $expectedStatus = $testCase['shouldAllow'] ? 200 : 403;

            expect($response->status())->toBe(
                $expectedStatus,
                "Failed for range {$testCase['range']}: expected " .
                ($testCase['shouldAllow'] ? 'allowed' : 'blocked')
            );
        }
    });

    it('checks IP whitelist before authentication', function () {
        $this->configurePluginForTest(['192.168.1.100']);

        $user = User::factory()->create();
        $apiKey = Str::random(32);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => $uuid = Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        ]);

        // Even with valid API key, should be blocked due to IP
        $response = $this->get("/test-route/$uuid?api_key=$apiKey");
        expect($response->status())->toBe(403);
        expect($response->json('error'))->toBe('Access denied');
    });

    it('handles empty whitelist array by allowing all', function () {
        $this->configurePluginForTest([]);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => $uuid = Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
        ]);

        $response = $this->get("/test-route/$uuid");
        expect($response->status())->toBe(200);
    });

    it('handles malformed IPs in whitelist gracefully', function () {
        $this->configurePluginForTest([
            'not-an-ip',
            '999.999.999.999',
            '192.168.1.0/abc',
        ]);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => $uuid = Str::uuid(),
            'creator_id' => $user->id,
            'settings' => createReportSettings(),
        ]);

        $response = $this->get("/test-route/$uuid");
        expect($response->status())->toBe(403);
    });
});
