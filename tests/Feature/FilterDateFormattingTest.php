<?php

declare(strict_types=1);

use Padmission\DataLens\Support\Utils;

describe('Filter Date Formatting', function () {

    test('formats ISO 8601 datetime strings with microseconds', function () {
        $value = '2025-07-22T09:29:50.185764Z';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('formats ISO 8601 datetime strings without microseconds', function () {
        $value = '2025-07-22T09:29:50Z';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('formats ISO 8601 datetime strings with space separator', function () {
        $value = '2025-07-22 09:29:50';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('formats simple date strings', function () {
        $value = '2025-07-22';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22');
    });

    test('returns non-date strings unchanged', function () {
        $value = 'John Doe';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('John Doe');
    });

    test('returns numeric values as strings', function () {
        $value = 12345;

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('12345');
    });

    test('returns empty string for null values', function () {
        $value = null;

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('');
    });

    test('handles array values by formatting each element', function () {
        $value = ['2025-07-22T09:29:50.185764Z', '2025-08-15T14:30:00Z'];

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22 09:29:50, 2025-08-15 14:30:00');
    });

    test('handles mixed array values', function () {
        $value = ['2025-07-22T09:29:50.185764Z', 'Regular String', 42];

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22 09:29:50, Regular String, 42');
    });

    test('respects custom datetime format configuration', function () {
        // Set custom datetime format
        config(['data-lens.date_formatting.default_datetime_format' => 'd/m/Y H:i']);

        $value = '2025-07-22T09:29:50.185764Z';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('22/07/2025 09:29');

        // Reset to default
        config(['data-lens.date_formatting.default_datetime_format' => 'Y-m-d H:i:s']);
    });

    test('handles invalid date strings gracefully', function () {
        $value = '2025-13-45'; // Invalid month and day

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-13-45');
    });

    test('handles malformed ISO strings gracefully', function () {
        $value = '2025-07-22T25:99:99Z'; // Invalid time

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22T25:99:99Z');
    });

    test('handles datetime with timezone offset', function () {
        $value = '2025-07-22T09:29:50+05:00';

        $formatted = Utils::formatFilterValue($value);

        // Should still parse and format as date
        expect($formatted)->toBeString();
    });

    test('preserves time-only strings unchanged', function () {
        $value = '09:29:50';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('09:29:50');
    });

    test('handles empty strings', function () {
        $value = '';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('');
    });

    test('handles arrays with null values', function () {
        $value = ['2025-07-22T09:29:50Z', null, 'text'];

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('2025-07-22 09:29:50, , text');
    });

    test('formats dates in different datetime formats', function () {
        config(['data-lens.date_formatting.default_datetime_format' => 'F j, Y H:i']);

        $value = '2025-07-22T09:29:50Z';

        $formatted = Utils::formatFilterValue($value);

        expect($formatted)->toBe('July 22, 2025 09:29');

        // Reset
        config(['data-lens.date_formatting.default_datetime_format' => 'Y-m-d H:i:s']);
    });

    test('handles various ISO 8601 formats', function () {
        $testCases = [
            '2025-07-22T09:29:50.185764Z' => '2025-07-22 09:29:50',
            '2025-07-22T09:29:50.185Z' => '2025-07-22 09:29:50',
            '2025-07-22T09:29:50Z' => '2025-07-22 09:29:50',
            '2025-07-22 09:29:50.185764' => '2025-07-22 09:29:50',
            '2025-07-22 09:29:50' => '2025-07-22 09:29:50',
            '2025-07-22' => '2025-07-22',
        ];

        foreach ($testCases as $input => $expected) {
            $formatted = Utils::formatFilterValue($input);
            expect($formatted)->toBe($expected, "Failed for input: {$input}");
        }
    });

});
