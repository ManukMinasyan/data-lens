<?php

declare(strict_types=1);

use Filament\Panel;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

/**
 * Sanctum is not a dev dependency of the package, so a request guard named
 * `sanctum` stands in for it: whatever user the test hands it is the token user.
 */
beforeEach(function (): void {
    $this->tokenUser = null;

    Auth::viaRequest('data-lens-test-token', fn (): ?Authenticatable => $this->tokenUser);
    config(['auth.guards.sanctum' => ['driver' => 'data-lens-test-token', 'provider' => 'users']]);
    Auth::forgetGuards();

    config(['data-lens.api.ip_whitelist' => []]);

    Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
        Route::get('{uuid}', [ReportController::class, 'show'])->middleware([DataLensApiAuth::class]);
        Route::get('{uuid}/data', [ReportController::class, 'data'])->middleware([DataLensApiAuth::class]);
        Route::get('{uuid}/whoami', fn (): array => ['id' => auth()->id()])->middleware([DataLensApiAuth::class]);
    });
});

function sanctumReport(?User $creator = null): CustomReport
{
    $creator ??= User::factory()->create();

    return CustomReport::factory()->createSimple([
        'api_uuid' => (string) Str::uuid(),
        'creator_id' => $creator->id,
        'data_model' => User::class,
        'settings' => createReportSettings(true, ApiAuthType::SANCTUM),
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
}

it('refuses a user the host view policy denies even when isAccessibleBy admits them', function (): void {
    $creator = User::factory()->create();
    $report = sanctumReport($creator);
    expect($report->isAccessibleBy($creator))->toBeTrue();

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'view' ? false : null);
    $this->tokenUser = $creator;

    $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data")->assertUnauthorized();
    $this->getJson("/api/data-lens/reports/{$report->api_uuid}")->assertUnauthorized();
});

it('admits a user the host view policy allows', function (): void {
    $report = sanctumReport();
    $viewer = User::factory()->create();
    expect($report->isAccessibleBy($viewer))->toBeFalse();

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'view' ? true : null);
    $this->tokenUser = $viewer;

    $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data")->assertOk();
});

it('refuses a user who cannot open any panel that runs Data Lens', function (): void {
    $creator = User::factory()->create();
    $report = sanctumReport($creator);

    $portalUser = new class extends User
    {
        protected $table = 'users';

        public function canAccessPanel(Panel $panel): bool
        {
            return false;
        }
    };
    $portalUser->setRawAttributes($creator->getAttributes(), true);
    $portalUser->exists = true;
    $this->tokenUser = $portalUser;

    $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data")->assertUnauthorized();
});

it('refuses a user model without panel access rules outside the local environment', function (): void {
    $report = sanctumReport();

    $plainUser = new class extends Model implements Authenticatable
    {
        use AuthenticatableTrait;

        protected $table = 'users';
    };
    $plainUser->setRawAttributes(['id' => $report->creator_id], true);
    $plainUser->exists = true;
    $this->tokenUser = $plainUser;

    $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data")->assertUnauthorized();
});

it('makes the token user the authenticated user for the rest of the request', function (): void {
    $creator = User::factory()->create();
    $report = sanctumReport($creator);
    $this->tokenUser = $creator;

    expect(auth()->id())->toBeNull();

    $this->getJson("/api/data-lens/reports/{$report->api_uuid}/whoami")
        ->assertOk()
        ->assertJson(['id' => $creator->id]);
});
