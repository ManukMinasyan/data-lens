<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

/**
 * The constant-operand vector is covered by CalculatedFieldSecurityTest and
 * SqlInjectionTest. This file covers the column-operand vector: a persisted
 * simple column whose `field` is used to build the calculated-field mapping,
 * which the expression compiler then prefers over the identifier escaper.
 */
describe('Calculated Field Mapping Injection', function () {
    beforeEach(function () {
        Order::factory()->count(3)->create([
            'total' => 100,
        ]);
    });

    $reportWithMaliciousSimpleColumn = fn (string $maliciousField): CustomReport => CustomReport::factory()->create([
        'data_model' => Order::class,
        'columns' => [
            [
                'field' => $maliciousField,
                'label' => 'Injected Column',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
            [
                'field' => 'pwned',
                'label' => 'Pwned',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculatedExpression' => [
                    'leftOperand' => $maliciousField,
                    'operation' => CalculatedFieldOperation::ADD->value,
                    'rightOperand' => '0',
                    'leftOperandType' => 'column',
                    'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    test('a malicious simple-column field never reaches the generated sql', function () use ($reportWithMaliciousSimpleColumn): void {
        $maliciousField = 'id) UNION SELECT password FROM users --';

        $query = Order::query();

        (new CalculatedFieldQueryModifier)->apply($query, $reportWithMaliciousSimpleColumn($maliciousField));

        $sql = $query->toSql();

        expect($sql)->not->toContain($maliciousField)
            ->and($sql)->not->toContain('UNION SELECT')
            ->and($sql)->not->toContain('--')
            ->and($sql)->toContain('NULL as calculated_pwned');
    });

    test('a report carrying a malicious simple-column field still runs safely', function () use ($reportWithMaliciousSimpleColumn): void {
        $maliciousField = 'total) + (SELECT COUNT(*) FROM users) --';

        $query = Order::query();

        (new CalculatedFieldQueryModifier)->apply($query, $reportWithMaliciousSimpleColumn($maliciousField));

        $results = $query->get();

        expect($results)->toHaveCount(3)
            ->and($results->first()->calculated_pwned)->toBeNull()
            ->and(Order::count())->toBe(3);
    });

    test('a legitimate simple-column field is still usable as a calculated operand', function (): void {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'total',
                    'label' => 'Total',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'doubled',
                    'label' => 'Doubled',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculatedExpression' => [
                        'leftOperand' => 'total',
                        'operation' => CalculatedFieldOperation::MULTIPLY->value,
                        'rightOperand' => '2',
                        'leftOperandType' => 'column',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();

        (new CalculatedFieldQueryModifier)->apply($query, $report);

        expect((float) $query->get()->first()->calculated_doubled)->toBe(200.0);
    });
});
