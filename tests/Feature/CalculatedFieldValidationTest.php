<?php

declare(strict_types=1);

use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

describe('Calculated Field Validation', function () {
    test('constructor throws exception for empty left operand', function () {
        expect(fn () => new CalculatedFieldExpression(
            leftOperand: '',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: '10',
            leftOperandType: 'constant',
            rightOperandType: 'constant'
        ))->toThrow(InvalidArgumentException::class, 'Left operand cannot be empty');
    });

    test('constructor throws exception for empty right operand', function () {
        expect(fn () => new CalculatedFieldExpression(
            leftOperand: '10',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: '',
            leftOperandType: 'constant',
            rightOperandType: 'constant'
        ))->toThrow(InvalidArgumentException::class, 'Right operand cannot be empty');
    });

    test('constructor throws exception for whitespace-only operands', function () {
        expect(fn () => new CalculatedFieldExpression(
            leftOperand: '   ',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: '10',
            leftOperandType: 'constant',
            rightOperandType: 'constant'
        ))->toThrow(InvalidArgumentException::class, 'Left operand cannot be empty');

        expect(fn () => new CalculatedFieldExpression(
            leftOperand: '10',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: '   ',
            leftOperandType: 'constant',
            rightOperandType: 'constant'
        ))->toThrow(InvalidArgumentException::class, 'Right operand cannot be empty');
    });

    test('constructor throws exception for invalid operand types', function () {
        expect(fn () => new CalculatedFieldExpression(
            leftOperand: '10',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: '20',
            leftOperandType: 'invalid',
            rightOperandType: 'constant'
        ))->toThrow(InvalidArgumentException::class, 'Invalid left operand type: invalid');

        expect(fn () => new CalculatedFieldExpression(
            leftOperand: '10',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: '20',
            leftOperandType: 'constant',
            rightOperandType: 'unknown'
        ))->toThrow(InvalidArgumentException::class, 'Invalid right operand type: unknown');
    });

    test('query modifier handles invalid calculated fields gracefully', function () {
        // Create a column with an invalid calculated expression
        // We'll bypass the constructor validation by creating it with valid data first
        $validExpression = new CalculatedFieldExpression(
            leftOperand: '10',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: '20',
            leftOperandType: 'constant',
            rightOperandType: 'constant'
        );

        // Now modify it to be invalid (simulating corrupted data from database)
        $invalidExpression = clone $validExpression;
        $invalidExpression->rightOperand = '';

        $columnData = new ColumnData(
            field: 'calculated_invalid',
            label: 'Invalid Calculation',
            type: ColumnType::NUMBER,
            classification: ColumnClassification::CALCULATED,
            calculatedExpression: $invalidExpression
        );

        $report = CustomReport::factory()->create([
            'data_model' => Order::class,
            'columns' => [$columnData],
        ]);

        $query = Order::query();
        $modifier = new CalculatedFieldQueryModifier;

        // This should not throw an exception but handle it gracefully
        expect(fn () => $modifier->apply($query, $report))->not->toThrow(Exception::class);

        // The query should have a NULL value for the invalid field
        $sql = $query->toSql();
        expect($sql)->toContain('NULL as calculated_calculated_invalid');
    });

    test('valid calculated expressions work correctly', function () {
        $expression = new CalculatedFieldExpression(
            leftOperand: '100',
            operation: CalculatedFieldOperation::MULTIPLY,
            rightOperand: '2',
            leftOperandType: 'constant',
            rightOperandType: 'constant'
        );

        expect($expression->leftOperand)->toBe('100');
        expect($expression->rightOperand)->toBe('2');
        expect($expression->operation)->toBe(CalculatedFieldOperation::MULTIPLY);
        expect($expression->leftOperandType)->toBe('constant');
        expect($expression->rightOperandType)->toBe('constant');

        $sql = $expression->toSqlExpression();
        expect($sql)->toBe('(100) * (2)');
    });

    test('calculated field with column operands validates correctly', function () {
        $expression = new CalculatedFieldExpression(
            leftOperand: 'total',
            operation: CalculatedFieldOperation::DIVIDE,
            rightOperand: 'quantity',
            leftOperandType: 'column',
            rightOperandType: 'column'
        );

        expect($expression->isLeftOperandColumn())->toBeTrue();
        expect($expression->isRightOperandColumn())->toBeTrue();
        expect($expression->isLeftOperandConstant())->toBeFalse();
        expect($expression->isRightOperandConstant())->toBeFalse();

        // Division should include zero protection
        $sql = $expression->toSqlExpression();
        expect($sql)->toContain('CASE WHEN');
        expect($sql)->toContain('THEN NULL ELSE');
    });

    test('mixed operand types work correctly', function () {
        $expression = new CalculatedFieldExpression(
            leftOperand: 'price',
            operation: CalculatedFieldOperation::MULTIPLY,
            rightOperand: '1.1',
            leftOperandType: 'column',
            rightOperandType: 'constant'
        );

        expect($expression->isLeftOperandColumn())->toBeTrue();
        expect($expression->isRightOperandConstant())->toBeTrue();

        $sql = $expression->toSqlExpression(['price' => 'products.price']);
        expect($sql)->toBe('(products.price) * (1.1)');
    });
});
