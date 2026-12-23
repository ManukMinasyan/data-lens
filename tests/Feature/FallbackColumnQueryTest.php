<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

function fallbackReport(array $sources, bool $treatBlankAsMissing = true): CustomReport
{
    return CustomReport::factory()->create([
        'data_model' => Order::class,
        'columns' => [
            [
                'field' => 'fb_contact',
                'label' => 'Status Or Fallback',
                'type' => ColumnType::TEXT->value,
                'classification' => ColumnClassification::FALLBACK->value,
                'fallback' => [
                    'sources' => $sources,
                    'treat_blank_as_missing' => $treatBlankAsMissing,
                ],
            ],
        ],
    ]);
}

it('selects the fallback expression under its alias', function (): void {
    $report = fallbackReport([
        ['type' => 'column', 'field' => 'status'],
        ['type' => 'literal', 'literal' => 'N/A'],
    ]);

    $sql = app(ReportDataService::class)->buildQuery($report)->toSql();

    expect($sql)->toContain('COALESCE(')
        ->and($sql)->toContain('as fallback_fb_contact');
});

it('resolves to the first source that has a value', function (): void {
    Order::factory()->create(['status' => 'shipped']);

    $report = fallbackReport([
        ['type' => 'column', 'field' => 'status'],
        ['type' => 'literal', 'literal' => 'N/A'],
    ]);

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect($row->fallback_fb_contact)->toBe('shipped');
});

it('falls through to the literal when the first source is null', function (): void {
    Order::factory()->create(['delivered_at' => null]);

    $report = fallbackReport([
        ['type' => 'column', 'field' => 'delivered_at'],
        ['type' => 'literal', 'literal' => 'N/A'],
    ]);

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect($row->fallback_fb_contact)->toBe('N/A');
});

it('treats a blank string as missing by default', function (): void {
    Order::factory()->create(['status' => '   ']);

    $report = fallbackReport([
        ['type' => 'column', 'field' => 'status'],
        ['type' => 'literal', 'literal' => 'N/A'],
    ]);

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect($row->fallback_fb_contact)->toBe('N/A');
});

it('keeps a blank string when blank handling is turned off', function (): void {
    Order::factory()->create(['status' => '']);

    $report = fallbackReport(
        [
            ['type' => 'column', 'field' => 'status'],
            ['type' => 'literal', 'literal' => 'N/A'],
        ],
        treatBlankAsMissing: false,
    );

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect($row->fallback_fb_contact)->toBe('');
});

it('walks a three source chain in order', function (): void {
    Order::factory()->create(['delivered_at' => null, 'total' => 42]);

    $report = fallbackReport([
        ['type' => 'column', 'field' => 'delivered_at'],
        ['type' => 'column', 'field' => 'total'],
        ['type' => 'literal', 'literal' => 'N/A'],
    ]);

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect((float) $row->fallback_fb_contact)->toBe(42.0);
});

it('survives alongside a calculated column despite the select reset', function (): void {
    $report = CustomReport::factory()->create([
        'data_model' => Order::class,
        'columns' => [
            [
                'field' => 'fb_contact',
                'label' => 'Fallback',
                'type' => ColumnType::TEXT->value,
                'classification' => ColumnClassification::FALLBACK->value,
                'fallback' => [
                    'sources' => [
                        ['type' => 'column', 'field' => 'status'],
                        ['type' => 'literal', 'literal' => 'N/A'],
                    ],
                ],
            ],
            [
                'field' => 'calc_total',
                'label' => 'Double Total',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => 'total',
                    'operation' => '*',
                    'rightOperand' => '2',
                    'leftOperandType' => 'column',
                    'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    $sql = app(ReportDataService::class)->buildQuery($report)->toSql();

    expect($sql)->toContain('COALESCE(')
        ->and($sql)->toContain('as calculated_calc_total');
});

it('does not eager load anything for a fallback column', function (): void {
    $report = fallbackReport([['type' => 'column', 'field' => 'status']]);

    expect(app(ReportDataService::class)->buildQuery($report)->getEagerLoads())->toBeEmpty();
});

it('binds literals rather than interpolating them', function (): void {
    $report = fallbackReport([
        ['type' => 'column', 'field' => 'status'],
        ['type' => 'literal', 'literal' => "'; DROP TABLE orders; --"],
    ]);

    $query = app(ReportDataService::class)->buildQuery($report);

    expect($query->toSql())->not->toContain('DROP TABLE')
        ->and($query->getBindings())->toContain("'; DROP TABLE orders; --");
});
