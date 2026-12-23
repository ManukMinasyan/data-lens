<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

it('degrades to NULL instead of fataling when the report has no data model', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $report = CustomReport::factory()->make([
        'data_model' => null,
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

    $query = app(CalculatedFieldQueryModifier::class)->apply(Order::query(), $report);

    // The unresolvable operands must degrade to NULL, matching every other
    // unresolvable path in the modifier, rather than `new null` fataling.
    expect($query->toSql())->toContain('calculated_calc_gross_rent');
});
