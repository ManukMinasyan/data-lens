<?php

declare(strict_types=1);

use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;

require_once __DIR__ . '/../Support/custom-dashboards-plugin-stubs.php';

function usersNameReport(User $creator, array $attributes = []): CustomReport
{
    return CustomReport::factory()->createSimple([
        'data_model' => User::class,
        'creator_id' => $creator->id,
        'settings' => createReportSettings(),
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
        ...$attributes,
    ]);
}

it('renders the results table without counting every matching row', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $users = User::factory()->count(3)->create();
    $report = usersNameReport($creator);

    $countQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$countQueries): void {
        if (str_contains(strtolower($query->sql), 'count(*)') && str_contains($query->sql, 'users')) {
            $countQueries[] = $query->sql;
        }
    });

    Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => $report,
        'pageClass' => ViewCustomReport::class,
    ])->assertCanSeeTableRecords($users);

    expect($countQueries)->toBe([]);
});

it('pages the custom dashboard report table without a total count', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = usersNameReport($creator);

    $widget = app(DataLensReportTableWidget::class);
    $widget->reportId = $report->id;

    expect($widget->table(Table::make($widget))->getPaginationMode())->toBe(PaginationMode::Simple);
});

it('keeps the total and last page in the reports api data response', function (): void {
    Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
        Route::get('{uuid}/data', [ReportController::class, 'data'])->middleware([DataLensApiAuth::class]);
    });
    $this->configurePluginForTest(null);
    $creator = User::factory()->create();
    $report = usersNameReport($creator, ['api_uuid' => Str::uuid()]);

    $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data")
        ->assertOk()
        ->assertJsonPath('total', User::query()->count())
        ->assertJsonPath('last_page', 1);
});
