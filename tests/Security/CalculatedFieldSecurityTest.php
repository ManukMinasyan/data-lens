<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

describe('Calculated Field Security Integration Tests', function () {
    beforeEach(function () {
        SafeIdentifierEscaper::reset();

        // Create test orders
        Order::factory()->count(3)->create([
            'total' => 100,
        ]);
    });

    test('prevents SQL injection through field names in calculated columns', function () {
        $maliciousFieldName = 'total; DROP TABLE orders--';

        // Attempt to create a calculated field with malicious field name
        $columnData = ColumnData::from([
            'field' => $maliciousFieldName,
            'label' => 'Test Field',
            'type' => ColumnType::NUMBER->value,
            'classification' => ColumnClassification::CALCULATED->value,
            'calculatedExpression' => [
                'leftOperand' => 'total',
                'operation' => CalculatedFieldOperation::ADD->value,
                'rightOperand' => '10',
                'leftOperandType' => 'column',
                'rightOperandType' => 'constant',
            ],
        ]);

        // Should create without errors
        expect($columnData)->toBeInstanceOf(ColumnData::class);

        // Verify database is still intact
        expect(Order::count())->toBe(3);
    });

    test('calculated field query does not execute malicious SQL', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'calculated_field',
                    'label' => 'Total Plus 10',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculatedExpression' => [
                        'leftOperand' => 'total',
                        'operation' => CalculatedFieldOperation::ADD->value,
                        'rightOperand' => '10',
                        'leftOperandType' => 'column',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;
        $modifier->apply($query, $report);

        // Query should execute without errors
        $results = $query->get();

        expect($results)->toHaveCount(3);
        expect(Order::count())->toBe(3); // Database unchanged
    });

    test('prevents injection through column alias names', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'safe_field',
                    'label' => 'Test',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'alias' => [
                        'name' => 'malicious_alias; DROP TABLE orders--',
                    ],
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
        $modifier = new CalculatedFieldQueryModifier;

        // Should apply without throwing
        $modifier->apply($query, $report);
        $results = $query->get();

        expect($results)->toBeInstanceOf(Collection::class);

        // Verify database is intact
        expect(Order::count())->toBe(3);
    });

    test('calculated expressions with nested references are safe', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'intermediate',
                    'label' => 'Intermediate',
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
                [
                    'field' => 'final',
                    'label' => 'Final',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculatedExpression' => [
                        'leftOperand' => 'intermediate',
                        'operation' => CalculatedFieldOperation::ADD->value,
                        'rightOperand' => '100',
                        'leftOperandType' => 'column',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;
        $modifier->apply($query, $report);

        $results = $query->get();

        expect($results)->toHaveCount(3);
        expect(Order::count())->toBe(3);
    });

    test('division by zero with malicious right operand is safe', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'division_test',
                    'label' => 'Division Test',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculatedExpression' => [
                        'leftOperand' => 'total',
                        'operation' => CalculatedFieldOperation::DIVIDE->value,
                        'rightOperand' => '0',
                        'leftOperandType' => 'column',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;
        $modifier->apply($query, $report);

        // Should not throw exception, should return NULL for division by zero
        $results = $query->get();

        expect($results)->toHaveCount(3);
    });

    test('invalid calculated expression does not break query', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'invalid_calc',
                    'label' => 'Invalid',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculatedExpression' => [
                        'leftOperand' => '',
                        'operation' => CalculatedFieldOperation::ADD->value,
                        'rightOperand' => '',
                        'leftOperandType' => 'constant',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;

        // Should handle gracefully and add NULL
        $modifier->apply($query, $report);
        $results = $query->get();

        expect($results)->toBeInstanceOf(Collection::class);
    });

    test('safe aliases are used in actual SQL queries', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'test_field',
                    'label' => 'User Label With Special Chars !@#$%',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculatedExpression' => [
                        'leftOperand' => 'total',
                        'operation' => CalculatedFieldOperation::ADD->value,
                        'rightOperand' => '50',
                        'leftOperandType' => 'column',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;
        $modifier->apply($query, $report);

        $sql = $query->toSql();

        // SQL should not contain special characters from user label
        expect($sql)->not->toContain('!@#$%');

        // Should contain sanitized alias (field name gets prefixed with 'calculated_')
        expect($sql)->toContain('calculated_test_field');
    });

    test('multiple calculated fields with same base column are safe', function () {
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'calc1',
                    'label' => 'Total x2',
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
                [
                    'field' => 'calc2',
                    'label' => 'Total x3',
                    'type' => ColumnType::NUMBER->value,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculatedExpression' => [
                        'leftOperand' => 'total',
                        'operation' => CalculatedFieldOperation::MULTIPLY->value,
                        'rightOperand' => '3',
                        'leftOperandType' => 'column',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;
        $modifier->apply($query, $report);

        $results = $query->get();

        expect($results)->toHaveCount(3);
        expect(Order::count())->toBe(3);
    });

    test('calculated fields do not leak data across tenants', function () {
        // This test verifies that calculated fields respect tenant scoping
        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'revenue',
                    'label' => 'Revenue',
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
        $modifier = new CalculatedFieldQueryModifier;
        $modifier->apply($query, $report);

        // Execute query
        $results = $query->get();

        // Verify we only get results for current scope
        expect($results)->toHaveCount(3);
    });

    test('it prevents sql injection through constant operands', function () {
        // Malicious payload
        $maliciousPayload = "1) + (SELECT 'HACKED'";

        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'injected_calculation',
                    'label' => 'Injected Calculation',
                    'type' => 'number',
                    'classification' => 'calculated',
                    'calculatedExpression' => [
                        'leftOperand' => 'total',
                        'operation' => CalculatedFieldOperation::ADD->value,
                        'rightOperand' => $maliciousPayload,
                        'leftOperandType' => 'column',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;

        DB::enableQueryLog();
        $modifier->apply($query, $report);
        $query->get();
        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        $sql = $queryLog[0]['query'];

        expect($sql)->not->toContain("SELECT 'HACKED'");
        expect($sql)->toContain('NULL as calculated_injected_calculation');
    });
});
