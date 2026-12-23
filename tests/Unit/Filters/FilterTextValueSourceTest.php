<?php

declare(strict_types=1);

use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\Utils\FilterTextRepresentation;

beforeEach(fn () => DataLens::resetFilterValues());
afterEach(fn () => DataLens::resetFilterValues());

test('field-source condition shows the compared column instead of an empty value', function (): void {
    $text = FilterTextRepresentation::forExpression([
        'type' => 'field_expression',
        'data' => [
            'field' => 'created_at',
            'operator' => 'on_or_after',
            'value_source' => 'field',
            'value_field' => 'updated_at',
        ],
    ]);

    expect($text)->toContain('Updated')
        ->and($text)->not->toContain('empty');
});

test('dynamic-source condition shows the registered value label', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('current_accounting_period')
            ->label('Current accounting period')
            ->type(FilterType::DATE)
            ->resolveUsing(fn () => now())
    );

    $text = FilterTextRepresentation::forExpression([
        'type' => 'field_expression',
        'data' => [
            'field' => 'created_at',
            'operator' => 'on_or_after',
            'value_source' => 'dynamic',
            'value_dynamic' => 'current_accounting_period',
        ],
    ]);

    expect($text)->toContain('Current accounting period');
});

test('literal-source condition summary is unchanged', function (): void {
    $text = FilterTextRepresentation::forExpression([
        'type' => 'field_expression',
        'data' => [
            'field' => 'created_at',
            'operator' => 'on_or_after',
            'value' => '2025-01-01',
        ],
    ]);

    expect($text)->toContain('Created')
        ->and($text)->toContain('2025');
});
