<?php

declare(strict_types=1);

use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Http\Controllers\Api\ReportController;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\KeyTiebreaker;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;
use Spatie\SimpleExcel\SimpleExcelReader;

require_once __DIR__ . '/../Support/custom-dashboards-plugin-stubs.php';

// One shared name ties every row, so only the key can order the pages.
function tiedNameUsersReport(User $creator, int $count, array $attributes = []): CustomReport
{
    User::factory()->count($count)->create(['name' => 'Same Name']);

    return CustomReport::factory()->createSimple([
        'data_model' => User::class,
        'creator_id' => $creator->id,
        'settings' => createReportSettings(),
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'sortable' => true],
            ['field' => 'email', 'label' => 'Email', 'type' => ColumnType::TEXT->value, 'sortable' => true],
        ],
        ...$attributes,
    ]);
}

/**
 * @return array<int, string>
 */
function captureUsersPageQueries(callable $callback): array
{
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'from ' . DB::getQueryGrammar()->wrapTable('users')) && str_contains($sql, 'limit')) {
            $queries[] = $query->sql;
        }
    });

    $callback();

    return $queries;
}

function usersKeyOrder(): string
{
    return 'order by ' . DB::getQueryGrammar()->wrap('users.id') . ' asc';
}

it('orders reports api pages by the primary key so every row comes back exactly once', function (): void {
    Route::middleware('api')->prefix('api/data-lens/reports')->group(function (): void {
        Route::get('{uuid}/data', [ReportController::class, 'data'])->middleware([DataLensApiAuth::class]);
    });
    $this->configurePluginForTest(null);
    $creator = User::factory()->create();
    $report = tiedNameUsersReport($creator, 6, ['api_uuid' => Str::uuid()]);

    $emails = [];
    $queries = captureUsersPageQueries(function () use ($report, &$emails): void {
        $page = 1;

        do {
            $response = $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data?per_page=2&page={$page}")->assertOk();
            $emails = [...$emails, ...array_column($response->json('data'), 'email')];
            $page++;
        } while ($page <= $response->json('last_page'));
    });

    expect($emails)->toHaveCount(User::query()->count())
        ->and(array_unique($emails))->toHaveCount(count($emails))
        ->and($queries)->not->toBeEmpty()
        ->each->toContain(usersKeyOrder());
});

it('orders each export id range by the primary key so the ranges do not overlap', function (): void {
    $creator = User::factory()->create();
    $report = tiedNameUsersReport($creator, 5);
    $total = User::query()->count();
    $ranges = User::query()->orderBy('id')->pluck('id')->chunk(2);

    $emails = [];
    $queries = captureUsersPageQueries(function () use ($report, $ranges, &$emails): void {
        foreach ($ranges as $range) {
            $tempPath = sys_get_temp_dir() . '/' . uniqid('data_lens_paging_', true) . '.csv';

            try {
                app(StreamingExportWriter::class)->write(new CustomReportExport($report, 'csv'), $tempPath, $range->first(), $range->last(), false);

                foreach (SimpleExcelReader::create($tempPath)->noHeaderRow()->getRows() as $row) {
                    $emails[] = array_values($row)[1];
                }
            } finally {
                @unlink($tempPath);
            }
        }
    });

    expect($emails)->toHaveCount($total)
        ->and(array_unique($emails))->toHaveCount($total)
        ->and($queries)->not->toBeEmpty()
        ->each->toContain(usersKeyOrder());
});

it('breaks ties on an existing sort with the primary key when reading a report in chunks', function (): void {
    $creator = User::factory()->create();
    $report = tiedNameUsersReport($creator, 3);
    $service = app(ReportDataService::class);

    $queries = captureUsersPageQueries(fn () => $service->getAllDataWithLazyCollection(
        $service->buildQuery($report)->orderBy('name'),
        $service->getColumns($report),
    ));

    expect($queries)->not->toBeEmpty()
        ->each->toContain('order by ' . DB::getQueryGrammar()->wrap('name') . ' asc, ' . DB::getQueryGrammar()->wrap('users.id') . ' asc');
});

it('breaks ties on the sorted column with the primary key in the results table', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = tiedNameUsersReport($creator, 3);

    $queries = captureUsersPageQueries(fn () => Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => $report,
        'pageClass' => ViewCustomReport::class,
    ])->call('sortTable', 'name'));

    expect(end($queries))->toEndWith(
        'order by ' . DB::getQueryGrammar()->wrap('name') . ' asc, ' . DB::getQueryGrammar()->wrap('id') . ' asc limit 11 offset 0'
    );
});

it('falls back to the primary key in the dashboard report table widget', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = tiedNameUsersReport($creator, 1);

    $widget = app(DataLensReportTableWidget::class);
    $widget->reportId = $report->id;

    expect($widget->table(Table::make($widget))->getDefaultSort(User::query(), 'asc'))->toBe('id');
});

it('adds the qualified primary key as the last sort', function (): void {
    $query = KeyTiebreaker::apply(User::query()->orderBy('name'));

    expect($query->getQuery()->orders)->toBe([
        ['column' => 'name', 'direction' => 'asc'],
        ['column' => 'users.id', 'direction' => 'asc'],
    ]);
});

it('does not repeat a primary key sort that is already on the query', function (string $column): void {
    $query = KeyTiebreaker::apply(User::query()->orderByDesc($column));

    expect($query->getQuery()->orders)->toBe([
        ['column' => $column, 'direction' => 'desc'],
    ]);
})->with(['id', 'users.id']);

it('leaves a model whose table has no primary key column unsorted', function (): void {
    $pivot = new class extends Pivot
    {
        protected $table = 'custom_report_user';
    };

    expect(KeyTiebreaker::apply($pivot->newQuery())->getQuery()->orders)->toBeNull();
});

it('leaves a model with no primary key unsorted', function (): void {
    $model = new class extends Model
    {
        protected $table = 'users';

        protected $primaryKey = null;
    };

    expect(KeyTiebreaker::apply($model->newQuery())->getQuery()->orders)->toBeNull();
});
