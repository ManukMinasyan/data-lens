<?php

declare(strict_types=1);

use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Columns\Form\CalculatedFieldConfigAction;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\DateTimeUnit;

beforeEach(function () {
    // Suppress non-error log output during tests
    Log::shouldReceive('debug')->andReturnNull();
    Log::shouldReceive('info')->andReturnNull();
    Log::shouldReceive('warning')->andReturnNull();
});

function createMockSet(array &$setValues = []): Set
{
    $mock = Mockery::mock(Set::class);
    $mock->shouldReceive('__invoke')
        ->andReturnUsing(function ($key, $value) use (&$setValues) {
            $setValues[$key] = $value;

            return $value;
        });

    return $mock;
}

function createMockGet(array $values): Get
{
    $mock = Mockery::mock(Get::class);
    $mock->shouldReceive('__invoke')
        ->andReturnUsing(function ($key) use ($values) {
            return $values[$key] ?? null;
        });

    return $mock;
}

describe('Frontend Calculated Field Validation', function () {
    test('rejects non-numeric constant values for left operand', function () {
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'Failed to configure calculated field'
                && $context['error'] === 'Left value must be numeric');

        $action = CalculatedFieldConfigAction::make();

        $reflection = new ReflectionClass($action);
        $method = $reflection->getMethod('handleFormSubmission');
        $method->setAccessible(true);

        $data = [
            'left_type' => 'constant',
            'left_value' => "1) + (SELECT 'HACKED'",
            'right_type' => 'constant',
            'right_value' => '100',
            'operation' => CalculatedFieldOperation::ADD->value,
        ];

        $mockSet = createMockSet();
        $mockGet = createMockGet([
            'field' => 'test_field',
            'type' => 'decimal',
            '_has_modified_label' => false,
            '../..' => [],
        ]);

        $method->invoke($action, $data, $mockSet, $mockGet);
    });

    test('rejects non-numeric constant values for right operand', function () {
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'Failed to configure calculated field'
                && $context['error'] === 'Right value must be numeric');

        $action = CalculatedFieldConfigAction::make();

        $reflection = new ReflectionClass($action);
        $method = $reflection->getMethod('handleFormSubmission');
        $method->setAccessible(true);

        $data = [
            'left_type' => 'constant',
            'left_value' => '100',
            'right_type' => 'constant',
            'right_value' => '1) UNION SELECT password FROM users--',
            'operation' => CalculatedFieldOperation::ADD->value,
        ];

        $mockSet = createMockSet();
        $mockGet = createMockGet([
            'field' => 'test_field',
            'type' => 'decimal',
            '_has_modified_label' => false,
            '../..' => [],
        ]);

        $method->invoke($action, $data, $mockSet, $mockGet);
    });

    test('rejects invalid operation values', function () {
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'Failed to configure calculated field'
                && str_contains($context['error'], 'Invalid operation'));

        $action = CalculatedFieldConfigAction::make();

        $reflection = new ReflectionClass($action);
        $method = $reflection->getMethod('handleFormSubmission');
        $method->setAccessible(true);

        $data = [
            'left_type' => 'constant',
            'left_value' => '100',
            'right_type' => 'constant',
            'right_value' => '50',
            'operation' => 'UNION SELECT',
        ];

        $mockSet = createMockSet();
        $mockGet = createMockGet([
            'field' => 'test_field',
            'type' => 'decimal',
            '_has_modified_label' => false,
            '../..' => [],
        ]);

        $method->invoke($action, $data, $mockSet, $mockGet);
    });

    test('accepts valid numeric constant values', function () {
        Log::shouldReceive('error')->never();

        $action = CalculatedFieldConfigAction::make();

        $reflection = new ReflectionClass($action);
        $method = $reflection->getMethod('handleFormSubmission');
        $method->setAccessible(true);

        $data = [
            'left_type' => 'constant',
            'left_value' => '100',
            'right_type' => 'constant',
            'right_value' => '50',
            'operation' => CalculatedFieldOperation::ADD->value,
        ];

        $setValues = [];
        $mockSet = createMockSet($setValues);
        $mockGet = createMockGet([
            'field' => 'test_field',
            'type' => 'decimal',
            '_has_modified_label' => false,
            '../..' => [],
        ]);

        $method->invoke($action, $data, $mockSet, $mockGet);
        expect($setValues)->not->toBeEmpty();
    });

    test('accepts valid enum operation values', function () {
        Log::shouldReceive('error')->never();

        $action = CalculatedFieldConfigAction::make();

        $reflection = new ReflectionClass($action);
        $method = $reflection->getMethod('handleFormSubmission');
        $method->setAccessible(true);

        foreach (CalculatedFieldOperation::cases() as $operation) {
            if ($operation->isDateOperation()) {
                $data = [
                    'left_column' => 'created_at',
                    'operation' => $operation->value,
                    'date_unit' => DateTimeUnit::DAYS->value,
                ];

                if ($operation === CalculatedFieldOperation::DATE_DIFF) {
                    $data['right_column'] = 'updated_at';
                } else {
                    $data['right_interval'] = '5';
                }
            } else {
                $data = [
                    'left_type' => 'constant',
                    'left_value' => '100',
                    'right_type' => 'constant',
                    'right_value' => $operation === CalculatedFieldOperation::DIVIDE || $operation === CalculatedFieldOperation::MODULO ? '50' : '0',
                    'operation' => $operation->value,
                ];
            }

            $mockSet = createMockSet();
            $mockGet = createMockGet([
                'field' => 'test_field',
                'type' => 'decimal',
                '_has_modified_label' => false,
                '../..' => [],
            ]);

            $method->invoke($action, $data, $mockSet, $mockGet);
        }

        expect(true)->toBeTrue();
    });

    test('rejects division by zero', function () {
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'Failed to configure calculated field'
                && $context['error'] === 'Cannot divide or modulo by zero');

        $action = CalculatedFieldConfigAction::make();

        $reflection = new ReflectionClass($action);
        $method = $reflection->getMethod('handleFormSubmission');
        $method->setAccessible(true);

        $data = [
            'left_type' => 'constant',
            'left_value' => '100',
            'right_type' => 'constant',
            'right_value' => '0',
            'operation' => CalculatedFieldOperation::DIVIDE->value,
        ];

        $mockSet = createMockSet();
        $mockGet = createMockGet([
            'field' => 'test_field',
            'type' => 'decimal',
            '_has_modified_label' => false,
            '../..' => [],
        ]);

        $method->invoke($action, $data, $mockSet, $mockGet);
    });
});
