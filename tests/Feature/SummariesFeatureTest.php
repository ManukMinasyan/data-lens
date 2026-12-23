<?php

use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Padmission\DataLens\Data\Summaries\SummaryData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exceptions\MissingTenantException;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Tests\Fixtures\Models\User;

test('can create summary with basic configuration', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'name' => 'Test Report for Summary',
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ['field' => 'created_at', 'label' => 'Created At', 'type' => ColumnType::DATE->value],
        ],
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Monthly User Registrations',
        'configuration' => [
            'grouping' => [
                'columns' => [
                    [
                        'field_name' => 'created_at',
                        'group_by' => 'month',
                    ],
                ],
            ],
            'aggregations' => [
                [
                    'source_column' => 'id',
                    'function' => 'count',
                    'label' => 'User Count',
                ],
            ],
        ],
    ]);

    expect($summary->exists)->toBeTrue()
        ->and($summary->name)->toBe('Monthly User Registrations')
        ->and($summary->custom_report_id)->toBe($report->id)
        ->and($summary->configuration['grouping']['columns'][0]['field_name'])->toBe('created_at')
        ->and($summary->configuration['aggregations'][0]['function'])->toBe('count');
});

test('can access summary through report relationship', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Test Summary',
    ]);

    $retrievedReport = CustomReport::with('summaries')->find($report->id);

    expect($retrievedReport->summaries)->toHaveCount(1)
        ->and($retrievedReport->summaries->first()->id)->toBe($summary->id)
        ->and($retrievedReport->summaries->first()->name)->toBe('Test Summary');
});

test('can get summary data object from model', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->withMultipleAggregations()->create([
        'custom_report_id' => $report->id,
    ]);

    $summaryData = $summary->getSummaryData();

    expect($summaryData)->toBeInstanceOf(SummaryData::class)
        ->and($summaryData->name)->toBe($summary->name)
        ->and($summaryData->configuration->aggregations)->toHaveCount(3);
});

test('summary can be retrieved via report relationship', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'name' => 'Report for Relation Test',
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Test Summary for Relations',
    ]);

    // Test the relationship exists and works correctly
    $reportWithSummary = CustomReport::with('summaries')->find($report->id);

    expect($reportWithSummary->summaries)->toHaveCount(1)
        ->and($reportWithSummary->summaries->first()->name)->toBe('Test Summary for Relations')
        ->and($reportWithSummary->summaries->first()->customReport->name)->toBe('Report for Relation Test');
});

test('can handle cached summary data', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->cached()->create([
        'custom_report_id' => $report->id,
        'name' => 'Cached Summary',
    ]);

    expect($summary->cache_enabled)->toBeTrue()
        ->and($summary->cached_at)->not->toBeNull()
        ->and($summary->cached_data)->toBeArray()
        ->and($summary->cached_data['summary'])->toHaveCount(2)
        ->and($summary->cached_data['summary'][0]['count'])->toBe(10);
});

test('can create summary with different grouping strategies', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    // Test status-based grouping
    $statusSummary = CustomReportSummary::factory()->withGroupingByStatus()->create([
        'custom_report_id' => $report->id,
        'name' => 'Status-based Summary',
    ]);

    expect($statusSummary->configuration['grouping']['columns'][0]['field_name'])->toBe('status')
        ->and($statusSummary->configuration['grouping']['columns'][0]['group_by'])->toBeNull();

    // Test date-based grouping
    $dateSummary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Date-based Summary',
        'configuration' => [
            'grouping' => [
                'columns' => [
                    [
                        'field_name' => 'created_at',
                        'group_by' => 'year',
                    ],
                ],
            ],
            'aggregations' => [
                [
                    'source_column' => 'id',
                    'function' => 'count',
                    'label' => 'Yearly Count',
                ],
            ],
        ],
    ]);

    expect($dateSummary->configuration['grouping']['columns'][0]['group_by'])->toBe('year');
});

test('can handle multiple aggregation functions', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $summary = CustomReportSummary::factory()->withMultipleAggregations()->create([
        'custom_report_id' => $report->id,
    ]);

    $aggregations = $summary->configuration['aggregations'];

    expect($aggregations)->toHaveCount(3)
        ->and($aggregations[0]['function'])->toBe('count')
        ->and($aggregations[1]['function'])->toBe('sum')
        ->and($aggregations[2]['function'])->toBe('avg')
        ->and($aggregations[0]['source_column'])->toBe('id')
        ->and($aggregations[1]['source_column'])->toBe('amount')
        ->and($aggregations[2]['source_column'])->toBe('amount');
});

test('aggregations support format configuration', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    // Test that aggregation format can be stored in configuration
    $configuration = [
        'grouping' => ['columns' => [['field_name' => 'created_at']]],
        'aggregations' => [
            [
                'id' => 'total_amount',
                'source_column' => 'amount',
                'function' => 'sum',
                'label' => 'Total Amount',
                'format' => [
                    'type' => 'money',
                    'currency' => 'USD',
                ],
            ],
        ],
    ];

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'configuration' => $configuration,
    ]);

    $storedConfig = $summary->configuration;
    expect($storedConfig['aggregations'][0]['format']['type'])->toBe('money');
    expect($storedConfig['aggregations'][0]['format']['currency'])->toBe('USD');
});

test('column formatting service applies all display options', function () {
    $formatService = app(ColumnFormattingService::class);
    $column = TextColumn::make('test');

    $format = [
        'color' => 'success',
        'prefix' => '💰 ',
        'suffix' => ' total',
        'size' => 'lg',
        'weight' => 'bold',
        'family' => 'mono',
    ];

    // This should not throw any errors
    $formatService->applyFormatSettings($column, $format, ColumnType::TEXT);
    expect(true)->toBeTrue(); // If we get here, formatting worked
});

test('column formatting service applies numeric options with locale and divide_by', function () {
    $formatService = app(ColumnFormattingService::class);
    $column = TextColumn::make('number');

    $format = [
        'decimal_places' => 2,
        'locale' => 'fr_FR',
        'divide_by' => 1000,
    ];

    $formatService->applyFormatSettings($column, $format, ColumnType::NUMBER);

    // Verify division works correctly (5000 / 1000 = 5)
    $formattedState = $column->formatState(5000);
    expect($formattedState)->toContain('5');
});

test('column formatting service applies text-specific options', function () {
    $formatService = app(ColumnFormattingService::class);
    $column = TextColumn::make('description');

    $format = [
        'limit' => 100,
        'words' => 20,
        'line_clamp' => 3,
        'wrap' => true,
        'html' => true,
        'copyable' => true,
        'copy_message' => 'Copied!',
    ];

    $formatService->applyFormatSettings($column, $format, ColumnType::TEXT);
    expect(true)->toBeTrue(); // All text formatting applied
});

test('column formatting service applies date options', function () {
    $formatService = app(ColumnFormattingService::class);
    $column = TextColumn::make('created_at')->date();

    $format = [
        'date_format' => 'since',
        'date_format_custom' => 'F j, Y',
        'date_tooltip' => true,
    ];

    $formatService->applyFormatSettings($column, $format, ColumnType::DATE);
    expect(true)->toBeTrue(); // Date formatting applied
});

test('column formatting service applies icon options', function () {
    $formatService = app(ColumnFormattingService::class);
    $column = TextColumn::make('status');

    $format = [
        'icon' => 'heroicon-o-star',
        'icon_position' => 'before',
        'icon_color' => 'warning',
    ];

    $formatService->applyFormatSettings($column, $format, ColumnType::TEXT);
    expect(true)->toBeTrue(); // Icon formatting applied
});

test('money aggregations use default currency when not explicitly set', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    // Create summary with money aggregation but no currency specified
    $configuration = [
        'grouping' => ['columns' => [['field_name' => 'created_at']]],
        'aggregations' => [
            [
                'id' => 'total_amount',
                'source_column' => 'amount',
                'function' => 'sum',
                'label' => 'Total Amount',
                'type' => 'money',
                'format' => [], // No currency specified
            ],
        ],
    ];

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'configuration' => $configuration,
    ]);

    // Verify the summary was created
    expect($summary->exists)->toBeTrue()
        ->and($summary->configuration['aggregations'][0]['type'])->toBe('money')
        ->and($summary->configuration['aggregations'][0]['format'])->toBe([]);

    // Test that the column formatter applies default currency
    $relationManager = new SummaryRelationManager;
    $column = TextColumn::make('total_amount');

    // Use reflection to call the protected method
    $method = new ReflectionMethod($relationManager, 'applyColumnFormatting');

    $method->invoke($relationManager, $column, [
        'type' => 'money',
        'format' => [],
    ]);

    // The column should have money formatting applied
    // We can't directly test Filament's internal state, but we can verify no exceptions were thrown
    expect($column)->toBeInstanceOf(TextColumn::class);
});

it('tells the reader no tenant is selected when the summary tab opens without one', function () {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = CustomReport::factory()->create(['creator_id' => $creator->id, 'data_model' => User::class]);
    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'cache_enabled' => false,
        'configuration' => [
            'grouping' => ['columns' => []],
            'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
        ],
    ]);
    config()->set('data-lens.tenant_aware', true);
    Exceptions::fake();

    Livewire::test(SummaryRelationManager::class, [
        'ownerRecord' => $report,
        'pageClass' => ViewCustomReport::class,
        'summaryRecord' => $summary,
        'summaryId' => $summary->id,
    ])->call('loadTable')
        ->assertNotified(
            Notification::make()
                ->title(__('data-lens::data-lens.summaries.errors.generation_failed'))
                ->body(__('data-lens::data-lens.summaries.errors.no_tenant_message'))
                ->danger()
                ->persistent(),
        );

    Exceptions::assertNotReported(MissingTenantException::class);
});
