<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Support\Filters\ValueSourceOperators;

test('supports single-value date and number operators', function (): void {
    expect(ValueSourceOperators::supports(DateCondition::ON_OR_AFTER->value))->toBeTrue()
        ->and(ValueSourceOperators::supports(NumberCondition::GREATER_THAN->value))->toBeTrue();
});

test('does not support range, no-value, relative, or null operators', function (): void {
    expect(ValueSourceOperators::supports(DateCondition::BETWEEN->value))->toBeFalse()
        ->and(ValueSourceOperators::supports(DateCondition::TODAY->value))->toBeFalse()
        ->and(ValueSourceOperators::supports(DateCondition::IN_THE_LAST->value))->toBeFalse()
        ->and(ValueSourceOperators::supports(NumberCondition::IS_NULL->value))->toBeFalse()
        ->and(ValueSourceOperators::supports(null))->toBeFalse();
});

test('appliesTo requires a date or number field type, not the operator alone', function (): void {
    // The bug: text/number/date all serialize EQUALS to "equals", so an
    // operator-only check leaked the value-source UI onto text fields.
    expect(ValueSourceOperators::appliesTo(FilterType::DATE, 'equals'))->toBeTrue()
        ->and(ValueSourceOperators::appliesTo(FilterType::NUMBER, 'equals'))->toBeTrue()
        ->and(ValueSourceOperators::appliesTo(FilterType::TEXT, 'equals'))->toBeFalse()
        ->and(ValueSourceOperators::appliesTo(FilterType::SELECT, 'equals'))->toBeFalse()
        ->and(ValueSourceOperators::appliesTo(FilterType::BOOLEAN, 'equals'))->toBeFalse()
        ->and(ValueSourceOperators::appliesTo(null, 'equals'))->toBeFalse();
});

test('appliesTo still rejects unsupported operators on date/number fields', function (): void {
    expect(ValueSourceOperators::appliesTo(FilterType::DATE, DateCondition::BETWEEN->value))->toBeFalse()
        ->and(ValueSourceOperators::appliesTo(FilterType::NUMBER, NumberCondition::IS_NULL->value))->toBeFalse()
        ->and(ValueSourceOperators::appliesTo(FilterType::DATE, null))->toBeFalse();
});

test('availableSources only offers a source that has choices', function (): void {
    // Number field with a sibling number column but no number-typed dynamic
    // value -> "dynamic" must NOT be offered (would be an empty picker).
    expect(ValueSourceOperators::availableSources(FilterType::NUMBER, 'equals', true, false))
        ->toBe(['literal', 'field']);

    // Date field with both a comparable field and a dynamic value -> all three.
    expect(ValueSourceOperators::availableSources(FilterType::DATE, 'on_or_after', true, true))
        ->toBe(['literal', 'field', 'dynamic']);

    // No comparable field, but a dynamic value exists.
    expect(ValueSourceOperators::availableSources(FilterType::DATE, 'equals', false, true))
        ->toBe(['literal', 'dynamic']);

    // Neither available -> only literal (caller hides the selector entirely).
    expect(ValueSourceOperators::availableSources(FilterType::NUMBER, 'equals', false, false))
        ->toBe(['literal']);
});

test('availableSources is empty for unsupported field types or operators', function (): void {
    expect(ValueSourceOperators::availableSources(FilterType::TEXT, 'equals', true, true))->toBe([])
        ->and(ValueSourceOperators::availableSources(FilterType::DATE, DateCondition::BETWEEN->value, true, true))->toBe([])
        ->and(ValueSourceOperators::availableSources(null, 'equals', true, true))->toBe([]);
});
