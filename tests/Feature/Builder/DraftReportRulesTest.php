<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Components\BasicInfoComponent;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ManageCustomReportSchedules;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Config::set('data-lens.features.sharing.user_sharing_enabled', true);
    Config::set('data-lens.api.ip_whitelist', []);

    $this->me = User::factory()->create();
    $this->other = User::factory()->create();

    $this->saved = CustomReport::factory()->createQuietly(['name' => 'Saved report', 'creator_id' => $this->me->id]);
    $this->myDraft = CustomReport::factory()->draft()->createQuietly(['name' => 'My draft', 'creator_id' => $this->me->id]);
    $this->othersDraft = CustomReport::factory()->draft()->createQuietly(['name' => 'Other draft', 'creator_id' => $this->other->id]);

    $this->actingAs($this->me);
});

it('hides drafts from the list by default', function (): void {
    Livewire::test(ListCustomReports::class)
        ->assertCanSeeTableRecords([$this->saved])
        ->assertCanNotSeeTableRecords([$this->myDraft, $this->othersDraft]);
});

it('keeps All selectable in the Drafts filter when the host makes every select searchable', function (): void {
    $field = SelectFilter::configureUsing(
        fn (SelectFilter $filter): SelectFilter => $filter->searchable()->preload(),
        fn (): Select => Livewire::test(ListCustomReports::class)->instance()->getTable()->getFilter('is_draft')->getFormField(),
    );

    expect($field->isSearchable())->toBeFalse()
        ->and($field->canSelectPlaceholder())->toBeTrue()
        ->and($field->getPlaceholder())->toBe(__('data-lens::data-lens.builder.filter.all'));
});

it('lists my drafts and no saved reports under the Drafts filter', function (): void {
    Livewire::test(ListCustomReports::class)
        ->filterTable('is_draft', true)
        ->assertCanSeeTableRecords([$this->myDraft])
        ->assertCanNotSeeTableRecords([$this->saved]);
});

it('lists saved reports and my drafts together when the Drafts filter is blank', function (): void {
    Livewire::test(ListCustomReports::class)
        ->filterTable('is_draft', '')
        ->assertCanSeeTableRecords([$this->saved, $this->myDraft])
        ->assertCanNotSeeTableRecords([$this->othersDraft]);
});

it('never shows another user\'s draft even when it is shared with them', function (): void {
    $this->othersDraft->users()->attach($this->me->id);
    $sharedReport = CustomReport::factory()->createQuietly(['name' => 'Shared report', 'creator_id' => $this->other->id]);
    $sharedReport->users()->attach($this->me->id);

    Livewire::test(ListCustomReports::class)
        ->set('activeTab', ListCustomReports::SHARED_WITH_ME_TAB)
        ->filterTable('is_draft', '')
        ->assertCanSeeTableRecords([$sharedReport])
        ->assertCanNotSeeTableRecords([$this->othersDraft])
        ->filterTable('is_draft', true)
        ->assertCanNotSeeTableRecords([$this->othersDraft]);
});

it('refuses to show a draft to anyone but its creator', function (): void {
    $this->myDraft->users()->attach($this->other->id);

    expect($this->myDraft->fresh()->isAccessibleBy($this->me))->toBeTrue()
        ->and($this->myDraft->fresh()->isAccessibleBy($this->other))->toBeFalse();
});

it('refuses a draft to a user it is shared with and to its tenant', function (): void {
    Config::set('data-lens.tenant_aware', true);
    Config::set('data-lens.features.sharing.tenant_sharing_enabled', true);

    $this->myDraft->forceFill(['shared_with_tenant' => true])->saveQuietly();
    $this->myDraft->users()->attach($this->other->id);

    expect($this->myDraft->fresh()->isAccessibleBy($this->other))->toBeFalse();
});

it('returns 404 for another user\'s draft even when the host policy allows everything', function (): void {
    Gate::before(fn (): bool => true);

    Livewire::actingAs($this->other)
        ->test(ViewCustomReport::class, ['record' => $this->myDraft->getRouteKey()])
        ->assertNotFound();

    Livewire::actingAs($this->me)
        ->test(ViewCustomReport::class, ['record' => $this->myDraft->getRouteKey()])
        ->assertSuccessful();
});

it('refuses sharing, schedules and api on drafts even for the creator', function (): void {
    Config::set('data-lens.scheduling.enabled', true);
    Config::set('data-lens.api.enabled', true);
    Gate::before(fn (): bool => true);

    expect(Utils::canShare($this->saved))->toBeTrue()
        ->and(Utils::canManageSchedules($this->saved))->toBeTrue()
        ->and(Utils::canManageApi($this->saved))->toBeTrue()
        ->and(Utils::canShare($this->myDraft))->toBeFalse()
        ->and(Utils::canManageSchedules($this->myDraft))->toBeFalse()
        ->and(Utils::canManageApi($this->myDraft))->toBeFalse();
});

it('refuses the schedules page for a draft', function (): void {
    Config::set('data-lens.scheduling.enabled', true);

    expect(ManageCustomReportSchedules::canAccess(['record' => $this->saved]))->toBeTrue()
        ->and(ManageCustomReportSchedules::canAccess(['record' => $this->myDraft]))->toBeFalse();
});

it('hides Duplicate on drafts', function (): void {
    Livewire::test(ListCustomReports::class)
        ->assertActionVisible(TestAction::make('replicate')->table($this->saved))
        ->filterTable('is_draft', '')
        ->assertActionHidden(TestAction::make('replicate')->table($this->myDraft));
});

it('hides the share with team toggle on drafts', function (): void {
    Config::set('data-lens.tenant_aware', true);
    Config::set('data-lens.features.sharing.tenant_sharing_enabled', true);
    Gate::before(fn (): bool => true);

    $toggleVisible = function (CustomReport $report): bool {
        $toggle = collect(BasicInfoComponent::getSchema())
            ->first(fn ($component): bool => $component->getName() === 'shared_with_tenant');

        $visible = (new ReflectionProperty($toggle, 'isVisible'))->getValue($toggle);

        return $toggle->evaluate($visible, ['record' => $report]);
    };

    expect($toggleVisible($this->saved))->toBeTrue()
        ->and($toggleVisible($this->myDraft))->toBeFalse();
});

describe('api', function (): void {
    beforeEach(function (): void {
        Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
            Route::get('{uuid}', [ReportController::class, 'show'])->middleware([DataLensApiAuth::class]);
            Route::get('{uuid}/data', [ReportController::class, 'data'])->middleware([DataLensApiAuth::class]);
        });
    });

    it('never serves a working copy through the api', function (): void {
        $apiReport = CustomReport::factory()->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $this->me->id,
            'settings' => createReportSettings(true),
        ]);

        $copy = CustomReport::factory()->workingCopyOf($apiReport)->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $this->me->id,
            'settings' => createReportSettings(true),
        ]);

        $this->getJson("/api/data-lens/reports/{$apiReport->api_uuid}/data")->assertOk();
        $this->getJson("/api/data-lens/reports/{$copy->api_uuid}/data")->assertNotFound();
        $this->getJson("/api/data-lens/reports/{$copy->api_uuid}")->assertNotFound();
    });

    it('never serves a draft protected by an api key', function (): void {
        $apiKey = Str::random(64);

        $draft = CustomReport::factory()->draft()->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $this->me->id,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        ]);

        $this->withHeader('X-API-Key', $apiKey)
            ->getJson("/api/data-lens/reports/{$draft->api_uuid}/data")
            ->assertNotFound();
    });

    it('makes the controller refuse a draft without the auth middleware', function (): void {
        Route::prefix('bare/reports')->group(function (): void {
            Route::get('{uuid}', [ReportController::class, 'show']);
            Route::get('{uuid}/data', [ReportController::class, 'data']);
        });

        $saved = CustomReport::factory()->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $this->me->id,
            'settings' => createReportSettings(true),
        ]);
        $draft = CustomReport::factory()->draft()->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $this->me->id,
            'settings' => createReportSettings(true),
        ]);

        $this->getJson("/bare/reports/{$saved->api_uuid}")->assertOk();
        $this->getJson("/bare/reports/{$draft->api_uuid}")->assertNotFound();
        $this->getJson("/bare/reports/{$draft->api_uuid}/data")->assertNotFound();
    });

    it('makes the auth middleware refuse a draft without the controller', function (): void {
        Route::middleware(DataLensApiAuth::class)->get('guarded/reports/{uuid}', fn (): string => 'reached');

        $saved = CustomReport::factory()->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $this->me->id,
            'settings' => createReportSettings(true),
        ]);
        $draft = CustomReport::factory()->draft()->createSimple([
            'data_model' => User::class,
            'api_uuid' => Str::uuid(),
            'creator_id' => $this->me->id,
            'settings' => createReportSettings(true),
        ]);

        $this->get("/guarded/reports/{$saved->api_uuid}")->assertOk()->assertSee('reached');
        $this->get("/guarded/reports/{$draft->api_uuid}")->assertNotFound();
    });
});

it('deletes only my working copy, not its original, from the Drafts list', function (): void {
    $copy = CustomReport::factory()->workingCopyOf($this->saved)->createQuietly(['creator_id' => $this->me->id]);

    Livewire::test(ListCustomReports::class)
        ->filterTable('is_draft', true)
        ->callAction(TestAction::make('delete')->table($copy));

    expect(CustomReport::query()->find($copy->id))->toBeNull()
        ->and(CustomReport::query()->find($this->saved->id))->not->toBeNull();
});
