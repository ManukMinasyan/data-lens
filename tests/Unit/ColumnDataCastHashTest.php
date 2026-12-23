<?php

declare(strict_types=1);

use Padmission\DataLens\Casts\ColumnDataCast;
use Padmission\DataLens\Enums\ColumnClassification;

describe('ColumnDataCast hash generation', function () {
    function callGenerateDeterministicFieldName(array $columnData): string
    {
        $cast = new ColumnDataCast;
        $method = new ReflectionMethod($cast, 'generateDeterministicFieldName');

        return $method->invoke($cast, $columnData);
    }

    test('includes dateUnit in hash when present', function () {
        $withDays = callGenerateDeterministicFieldName([
            'classification' => ColumnClassification::CALCULATED->value,
            'calculated_expression' => [
                'leftOperand' => 'created_at',
                'operation' => 'date_add',
                'rightOperand' => '7',
                'leftOperandType' => 'column',
                'rightOperandType' => 'constant',
                'dateUnit' => 'days',
            ],
        ]);

        $withWeeks = callGenerateDeterministicFieldName([
            'classification' => ColumnClassification::CALCULATED->value,
            'calculated_expression' => [
                'leftOperand' => 'created_at',
                'operation' => 'date_add',
                'rightOperand' => '7',
                'leftOperandType' => 'column',
                'rightOperandType' => 'constant',
                'dateUnit' => 'weeks',
            ],
        ]);

        expect($withDays)->toStartWith('calc_')
            ->and($withWeeks)->toStartWith('calc_')
            ->and($withDays)->not->toBe($withWeeks);
    });

    test('hash remains unchanged when dateUnit is null', function () {
        $withoutDateUnit = callGenerateDeterministicFieldName([
            'classification' => ColumnClassification::CALCULATED->value,
            'calculated_expression' => [
                'leftOperand' => 'price',
                'operation' => 'multiply',
                'rightOperand' => 'quantity',
                'leftOperandType' => 'column',
                'rightOperandType' => 'column',
            ],
        ]);

        $withNullDateUnit = callGenerateDeterministicFieldName([
            'classification' => ColumnClassification::CALCULATED->value,
            'calculated_expression' => [
                'leftOperand' => 'price',
                'operation' => 'multiply',
                'rightOperand' => 'quantity',
                'leftOperandType' => 'column',
                'rightOperandType' => 'column',
                'dateUnit' => null,
            ],
        ]);

        expect($withoutDateUnit)->toBe($withNullDateUnit);
    });

    test('generates deterministic hash for same inputs', function () {
        $first = callGenerateDeterministicFieldName([
            'calculated_expression' => [
                'leftOperand' => 'created_at',
                'operation' => 'date_add',
                'rightOperand' => '30',
                'leftOperandType' => 'column',
                'rightOperandType' => 'constant',
                'dateUnit' => 'days',
            ],
        ]);

        $second = callGenerateDeterministicFieldName([
            'calculated_expression' => [
                'leftOperand' => 'created_at',
                'operation' => 'date_add',
                'rightOperand' => '30',
                'leftOperandType' => 'column',
                'rightOperandType' => 'constant',
                'dateUnit' => 'days',
            ],
        ]);

        expect($first)->toBe($second);
    });
});
