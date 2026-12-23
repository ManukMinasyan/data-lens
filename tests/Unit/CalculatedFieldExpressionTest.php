<?php

declare(strict_types=1);

use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Enums\CalculatedFieldOperation;

it('creates calculated field expression with basic addition', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: 'tax',
        leftOperandType: 'column',
        rightOperandType: 'column',
        leftOperandLabel: 'Price',
        rightOperandLabel: 'Tax'
    );

    expect($expression->leftOperand)->toBe('price');
    expect($expression->operation)->toBe(CalculatedFieldOperation::ADD);
    expect($expression->rightOperand)->toBe('tax');
    expect($expression->toHumanReadable())->toBe('Price + Tax');
});

it('handles constant operands correctly', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::MULTIPLY,
        rightOperand: '1.1',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        leftOperandLabel: 'Price'
    );

    expect($expression->isLeftOperandColumn())->toBeTrue();
    expect($expression->isRightOperandConstant())->toBeTrue();
    expect($expression->getRightOperandValue())->toBe(1.1);
});

it('generates correct SQL for basic operations', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'quantity',
        operation: CalculatedFieldOperation::MULTIPLY,
        rightOperand: 'price',
        leftOperandType: 'column',
        rightOperandType: 'column'
    );

    $columnMappings = [
        'quantity' => 'orders.quantity',
        'price' => 'products.price',
    ];

    $sql = $expression->toSqlExpression($columnMappings);
    expect($sql)->toBe('(orders.quantity) * (products.price)');
});

it('handles division by zero protection', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'total',
        operation: CalculatedFieldOperation::DIVIDE,
        rightOperand: 'count',
        leftOperandType: 'column',
        rightOperandType: 'column'
    );

    $columnMappings = [
        'total' => 'summary.total',
        'count' => 'summary.count',
    ];

    $sql = $expression->toSqlExpression($columnMappings);
    expect($sql)->toContain('CASE WHEN');
    expect($sql)->toContain('= 0 THEN NULL');
    expect($sql)->toContain('summary.total');
    expect($sql)->toContain('summary.count');
});

it('handles modulo operation with zero protection', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'number',
        operation: CalculatedFieldOperation::MODULO,
        rightOperand: '10',
        leftOperandType: 'column',
        rightOperandType: 'constant'
    );

    $columnMappings = ['number' => 'data.number'];

    $sql = $expression->toSqlExpression($columnMappings);
    expect($sql)->toContain('CASE WHEN (10) = 0 THEN NULL');
    expect($sql)->toContain('(data.number) % (10)');
});

it('works with constants only', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: '100',
        operation: CalculatedFieldOperation::SUBTRACT,
        rightOperand: '25',
        leftOperandType: 'constant',
        rightOperandType: 'constant'
    );

    $sql = $expression->toSqlExpression();
    expect($sql)->toBe('(100) - (25)');
});

it('generates human readable labels correctly', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'field1',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: '100',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        leftOperandLabel: 'Total Amount',
        rightOperandLabel: null
    );

    expect($expression->toHumanReadable())->toBe('Total Amount + 100');
});

it('throws an exception for invalid left operand type', function () {
    $this->expectException(InvalidArgumentException::class);

    new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: 'tax',
        leftOperandType: 'invalid',
        rightOperandType: 'column'
    );
});

it('throws an exception for invalid right operand type', function () {
    $this->expectException(InvalidArgumentException::class);

    new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: 'tax',
        leftOperandType: 'column',
        rightOperandType: 'invalid'
    );
});

it('throws an exception for empty left operand', function () {
    $this->expectException(InvalidArgumentException::class);

    new CalculatedFieldExpression(
        leftOperand: '',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: 'tax',
        leftOperandType: 'column',
        rightOperandType: 'column'
    );
});

it('throws an exception for empty right operand', function () {
    $this->expectException(InvalidArgumentException::class);

    new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: '',
        leftOperandType: 'column',
        rightOperandType: 'column'
    );
});

it('generates DATE_ADD SQL expression', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'created_at',
        operation: CalculatedFieldOperation::DATE_ADD,
        rightOperand: '30',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        leftOperandLabel: 'Created At',
        rightOperandLabel: '30',
        dateUnit: 'days'
    );

    $columnMappings = ['created_at' => 'orders.created_at'];

    $sql = $expression->toSqlExpression($columnMappings);
    expect($sql)->toBe('DATE_ADD(orders.created_at, INTERVAL 30 DAY)');
});

it('generates DATE_SUB SQL expression', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'expires_at',
        operation: CalculatedFieldOperation::DATE_SUBTRACT,
        rightOperand: '7',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        leftOperandLabel: 'Expires At',
        rightOperandLabel: '7',
        dateUnit: 'weeks'
    );

    $columnMappings = ['expires_at' => 'subscriptions.expires_at'];

    $sql = $expression->toSqlExpression($columnMappings);
    expect($sql)->toBe('DATE_SUB(subscriptions.expires_at, INTERVAL 7 WEEK)');
});

it('generates TIMESTAMPDIFF SQL expression for DATE_DIFF', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'end_date',
        operation: CalculatedFieldOperation::DATE_DIFF,
        rightOperand: 'start_date',
        leftOperandType: 'column',
        rightOperandType: 'column',
        leftOperandLabel: 'End Date',
        rightOperandLabel: 'Start Date',
        dateUnit: 'months'
    );

    $columnMappings = [
        'end_date' => 'projects.end_date',
        'start_date' => 'projects.start_date',
    ];

    $sql = $expression->toSqlExpression($columnMappings);
    expect($sql)->toBe('TIMESTAMPDIFF(MONTH, projects.start_date, projects.end_date)');
});

it('generates correct human readable text for DATE_ADD', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'created_at',
        operation: CalculatedFieldOperation::DATE_ADD,
        rightOperand: '30',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        leftOperandLabel: 'Created At',
        rightOperandLabel: '30',
        dateUnit: 'days'
    );

    expect($expression->toHumanReadable())->toBe('Created At + 30 days');
});

it('generates correct human readable text for DATE_SUBTRACT', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'expires_at',
        operation: CalculatedFieldOperation::DATE_SUBTRACT,
        rightOperand: '1',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        leftOperandLabel: 'Expires At',
        rightOperandLabel: '1',
        dateUnit: 'years'
    );

    expect($expression->toHumanReadable())->toBe('Expires At - 1 years');
});

it('generates correct human readable text for DATE_DIFF', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'end_date',
        operation: CalculatedFieldOperation::DATE_DIFF,
        rightOperand: 'start_date',
        leftOperandType: 'column',
        rightOperandType: 'column',
        leftOperandLabel: 'End Date',
        rightOperandLabel: 'Start Date',
        dateUnit: 'quarters'
    );

    expect($expression->toHumanReadable())->toBe('End Date ↔ Start Date (quarters)');
});

it('includes dateUnit in toArray output', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'created_at',
        operation: CalculatedFieldOperation::DATE_ADD,
        rightOperand: '30',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        dateUnit: 'days'
    );

    $array = $expression->toArray();
    expect($array)->toHaveKey('dateUnit', 'days');
});

it('serializes dateUnit as null for arithmetic expressions', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: 'tax',
        leftOperandType: 'column',
        rightOperandType: 'column'
    );

    $array = $expression->toArray();
    expect($array)->toHaveKey('dateUnit', null);
});

it('restores dateUnit from serialized data via from()', function () {
    $data = [
        'leftOperand' => 'created_at',
        'operation' => 'date_add',
        'rightOperand' => '30',
        'leftOperandType' => 'column',
        'rightOperandType' => 'constant',
        'dateUnit' => 'days',
    ];

    $expression = CalculatedFieldExpression::from($data);

    expect($expression->dateUnit)->toBe('days');
    expect($expression->operation)->toBe(CalculatedFieldOperation::DATE_ADD);
});

it('deserializes existing arithmetic expressions without dateUnit', function () {
    $data = [
        'leftOperand' => 'price',
        'operation' => '+',
        'rightOperand' => 'tax',
        'leftOperandType' => 'column',
        'rightOperandType' => 'column',
    ];

    $expression = CalculatedFieldExpression::from($data);

    expect($expression->dateUnit)->toBeNull();
    expect($expression->operation)->toBe(CalculatedFieldOperation::ADD);
});

it('supports all DateTimeUnit values in DATE_ADD SQL', function (string $unit, string $sqlUnit) {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'created_at',
        operation: CalculatedFieldOperation::DATE_ADD,
        rightOperand: '1',
        leftOperandType: 'column',
        rightOperandType: 'constant',
        dateUnit: $unit
    );

    $columnMappings = ['created_at' => 'orders.created_at'];

    $sql = $expression->toSqlExpression($columnMappings);
    expect($sql)->toBe("DATE_ADD(orders.created_at, INTERVAL 1 {$sqlUnit})");
})->with([
    'days' => ['days', 'DAY'],
    'weeks' => ['weeks', 'WEEK'],
    'months' => ['months', 'MONTH'],
    'quarters' => ['quarters', 'QUARTER'],
    'years' => ['years', 'YEAR'],
]);

it('defaults dateUnit to null for backward compatibility', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: 'tax',
        leftOperandType: 'column',
        rightOperandType: 'column'
    );

    expect($expression->dateUnit)->toBeNull();
});
