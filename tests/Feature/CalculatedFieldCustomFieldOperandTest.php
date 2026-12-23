<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

function calculatedReportWithCustomFieldOperands(): CustomReport
{
    return CustomReport::factory()->create([
        'data_model' => Order::class,
        'columns' => [
            [
                'field' => 'custom_fields::monthly_rent',
                'label' => 'Monthly Rent',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
            [
                'field' => 'custom_fields::utility_allowance',
                'label' => 'Utility Allowance',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
            [
                'field' => 'calc_gross_rent',
                'label' => 'Gross Rent',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => 'custom_fields::monthly_rent',
                    'operation' => '+',
                    'rightOperand' => 'custom_fields::utility_allowance',
                    'leftOperandType' => 'column',
                    'rightOperandType' => 'column',
                ],
            ],
        ],
    ]);
}

it('never emits a raw custom field identifier into calculated field sql', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $sql = app(ReportDataService::class)->buildQuery(calculatedReportWithCustomFieldOperands())->toSql();

    // The two shapes this used to produce, both of which are invalid SQL:
    //   (custom_fields::monthly_rent) + (custom_fields::utility_allowance)
    //   (`custom_fields::monthly_rent`) + (`custom_fields::utility_allowance`)
    expect($sql)->not->toContain('custom_fields::')
        ->and($sql)->not->toContain('custom_fields__');
});

it('executes without a database error when a calculated field references custom fields', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    Order::factory()->create();

    $report = calculatedReportWithCustomFieldOperands();

    expect(fn () => app(ReportDataService::class)->buildQuery($report)->get())
        ->not->toThrow(QueryException::class);
});

it('still compiles ordinary column operands correctly', function (): void {
    $report = CustomReport::factory()->create([
        'data_model' => Order::class,
        'columns' => [
            [
                'field' => 'calc_double',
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

    Order::factory()->create(['total' => 21]);

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect((float) $row->calculated_calc_double)->toBe(42.0);
});
