<?php

declare(strict_types=1);

use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Enums\CalculatedFieldOperation;

it('validates calculated field expression creation', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'field1',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: 'field2',
        leftOperandType: 'column',
        rightOperandType: 'column'
    );

    expect($expression->leftOperand)->toBe('field1');
    expect($expression->operation)->toBe(CalculatedFieldOperation::ADD);
    expect($expression->rightOperand)->toBe('field2');
    expect($expression->toHumanReadable())->toBe('field1 + field2');
});

it('validates calculated field expression with constants', function () {
    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::MULTIPLY,
        rightOperand: '1.1',
        leftOperandType: 'column',
        rightOperandType: 'constant'
    );

    expect($expression->isRightOperandConstant())->toBeTrue();
    expect($expression->getRightOperandValue())->toBe(1.1);
    expect($expression->toSqlExpression(['price' => 'products.price']))->toBe('(products.price) * (1.1)');
});
