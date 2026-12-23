<?php

declare(strict_types=1);

use Padmission\DataLens\Columns\Form\FormatConfigAction;

describe('FormatConfigAction', function () {
    describe('filterFormatData', function () {
        test('converts none sentinel to empty string for thousands_separator', function () {
            $action = new FormatConfigAction;
            $method = new ReflectionMethod($action, 'filterFormatData');

            $result = $method->invoke($action, [
                'thousands_separator' => 'none',
                'decimal_places' => 2,
            ]);

            expect($result)
                ->toHaveKey('thousands_separator')
                ->and($result['thousands_separator'])->toBe('');
        });

        test('preserves explicit thousands_separator characters', function () {
            $action = new FormatConfigAction;
            $method = new ReflectionMethod($action, 'filterFormatData');

            $result = $method->invoke($action, [
                'thousands_separator' => ',',
            ]);

            expect($result['thousands_separator'])->toBe(',');
        });

        test('filters out null thousands_separator', function () {
            $action = new FormatConfigAction;
            $method = new ReflectionMethod($action, 'filterFormatData');

            $result = $method->invoke($action, [
                'thousands_separator' => null,
                'decimal_places' => 2,
            ]);

            expect($result)->not->toHaveKey('thousands_separator')
                ->and($result)->toHaveKey('decimal_places');
        });

        test('filters out null and empty string values for non-separator keys', function () {
            $action = new FormatConfigAction;
            $method = new ReflectionMethod($action, 'filterFormatData');

            $result = $method->invoke($action, [
                'prefix' => null,
                'suffix' => '',
                'color' => 'primary',
            ]);

            expect($result)->not->toHaveKey('prefix')
                ->and($result)->not->toHaveKey('suffix')
                ->and($result)->toHaveKey('color');
        });
    });

    describe('fillForm thousands_separator mapping', function () {
        test('converts empty string to none sentinel when loading form data', function () {
            $action = new FormatConfigAction;
            $method = new ReflectionMethod($action, 'mapThousandsSeparatorForForm');

            $result = $method->invoke($action, [
                'thousands_separator' => '',
                'decimal_places' => 2,
            ]);

            expect($result['thousands_separator'])->toBe('none')
                ->and($result['decimal_places'])->toBe(2);
        });

        test('preserves explicit characters when loading form data', function () {
            $action = new FormatConfigAction;
            $method = new ReflectionMethod($action, 'mapThousandsSeparatorForForm');

            $result = $method->invoke($action, [
                'thousands_separator' => '.',
            ]);

            expect($result['thousands_separator'])->toBe('.');
        });

        test('leaves data unchanged when thousands_separator not present', function () {
            $action = new FormatConfigAction;
            $method = new ReflectionMethod($action, 'mapThousandsSeparatorForForm');

            $result = $method->invoke($action, [
                'decimal_places' => 2,
            ]);

            expect($result)->not->toHaveKey('thousands_separator');
        });
    });
});
