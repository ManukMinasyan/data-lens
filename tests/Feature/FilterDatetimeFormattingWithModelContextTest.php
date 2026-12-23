<?php

declare(strict_types=1);

use Padmission\DataLens\Support\Utils;

describe('Filter DateTime Formatting With Model Context', function () {

    beforeEach(function () {
        // Define test models inline
        if (! class_exists('TestModelWithDateCast')) {
            eval('
                class TestModelWithDateCast extends Illuminate\Database\Eloquent\Model
                {
                    protected $table = "test_models";
                    protected $casts = [
                        "published_at" => "date",
                        "archived_at" => "datetime",
                        "created_at" => "datetime:Y-m-d H:i:s",
                        "notified_at" => "datetime",
                    ];
                }
            ');
        }

        if (! class_exists('TestModelWithoutCasts')) {
            eval('
                class TestModelWithoutCasts extends Illuminate\Database\Eloquent\Model
                {
                    protected $table = "test_models";
                    protected $casts = [];
                }
            ');
        }
    });

    test('formats datetime field with time when model and field have datetime cast', function () {
        $value = '2025-07-22T09:29:50.185764Z';
        $model = 'TestModelWithDateCast';
        $field = 'archived_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('formats date field without time when model and field have date cast', function () {
        $value = '2025-07-22T09:29:50.185764Z';
        $model = 'TestModelWithDateCast';
        $field = 'published_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22');
    });

    test('formats datetime with explicit cast format', function () {
        $value = '2025-07-22T09:29:50.185764Z';
        $model = 'TestModelWithDateCast';
        $field = 'created_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('falls back to datetime format when field has no cast but value has time', function () {
        $value = '2025-07-22T09:29:50.185764Z';
        $model = 'TestModelWithoutCasts';
        $field = 'some_field';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('falls back to date format when field has no cast and value has no time', function () {
        $value = '2025-07-22';
        $model = 'TestModelWithoutCasts';
        $field = 'some_field';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22');
    });

    test('handles datetime with space separator and datetime cast', function () {
        $value = '2025-07-22 09:29:50';
        $model = 'TestModelWithDateCast';
        $field = 'notified_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('handles datetime with space separator and date cast', function () {
        $value = '2025-07-22 00:00:00';
        $model = 'TestModelWithDateCast';
        $field = 'published_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22');
    });

    test('works without model context by detecting time component', function () {
        $datetimeValue = '2025-07-22T09:29:50.185764Z';
        $dateValue = '2025-07-22';

        expect(Utils::formatFilterValue($datetimeValue))->toBe('2025-07-22 09:29:50');
        expect(Utils::formatFilterValue($dateValue))->toBe('2025-07-22');
    });

    test('handles array of datetime values with model context', function () {
        $values = ['2025-07-22T09:29:50Z', '2025-08-15T14:30:00Z'];
        $model = 'TestModelWithDateCast';
        $field = 'archived_at';

        $formatted = Utils::formatFilterValue($values, $model, $field);

        expect($formatted)->toBe('2025-07-22 09:29:50, 2025-08-15 14:30:00');
    });

    test('handles array of date values with model context', function () {
        $values = ['2025-07-22', '2025-08-15'];
        $model = 'TestModelWithDateCast';
        $field = 'published_at';

        $formatted = Utils::formatFilterValue($values, $model, $field);

        expect($formatted)->toBe('2025-07-22, 2025-08-15');
    });

    test('handles null model gracefully', function () {
        $value = '2025-07-22T09:29:50.185764Z';

        $formatted = Utils::formatFilterValue($value, null, 'some_field');

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('handles null field gracefully', function () {
        $value = '2025-07-22T09:29:50.185764Z';

        $formatted = Utils::formatFilterValue($value, 'TestModelWithDateCast', null);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('handles non-existent model class gracefully', function () {
        $value = '2025-07-22T09:29:50.185764Z';

        $formatted = Utils::formatFilterValue($value, 'NonExistentModel', 'some_field');

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('respects configured date format for date casts', function () {
        config(['data-lens.date_formatting.default_date_format' => 'd/m/Y']);

        $value = '2025-07-22T09:29:50.185764Z';
        $model = 'TestModelWithDateCast';
        $field = 'published_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('22/07/2025');

        config(['data-lens.date_formatting.default_date_format' => 'Y-m-d']);
    });

    test('respects configured datetime format for datetime casts', function () {
        config(['data-lens.date_formatting.default_datetime_format' => 'd/m/Y H:i:s']);

        $value = '2025-07-22T09:29:50.185764Z';
        $model = 'TestModelWithDateCast';
        $field = 'archived_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('22/07/2025 09:29:50');

        config(['data-lens.date_formatting.default_datetime_format' => 'Y-m-d H:i:s']);
    });

    test('handles timestamps with microseconds', function () {
        $value = '2025-07-22T09:29:50.185764Z';
        $model = 'TestModelWithDateCast';
        $field = 'archived_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBe('2025-07-22 09:29:50');
    });

    test('handles timestamps with timezone indicators', function () {
        $value = '2025-07-22T09:29:50+05:00';
        $model = 'TestModelWithDateCast';
        $field = 'archived_at';

        $formatted = Utils::formatFilterValue($value, $model, $field);

        expect($formatted)->toBeString();
        expect($formatted)->toContain('2025');
    });

    test('backward compatibility - works without model and field parameters', function () {
        $datetimeValue = '2025-07-22T09:29:50.185764Z';
        $dateValue = '2025-07-22';
        $textValue = 'John Doe';
        $nullValue = null;

        expect(Utils::formatFilterValue($datetimeValue))->toBe('2025-07-22 09:29:50');
        expect(Utils::formatFilterValue($dateValue))->toBe('2025-07-22');
        expect(Utils::formatFilterValue($textValue))->toBe('John Doe');
        expect(Utils::formatFilterValue($nullValue))->toBe('');
    });

});
