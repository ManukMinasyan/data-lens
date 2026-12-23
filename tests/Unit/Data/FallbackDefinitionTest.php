<?php

declare(strict_types=1);

use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\FallbackSourceType;

test('hydrates an ordered source list from snake_case keys', function (): void {
    $definition = FallbackDefinition::from([
        'sources' => [
            ['type' => 'column', 'field' => 'mobile_phone'],
            ['type' => 'column', 'field' => 'custom_fields::emergency_phone', 'relationship' => 'household'],
            ['type' => 'literal', 'literal' => 'N/A'],
        ],
        'treat_blank_as_missing' => true,
    ]);

    expect($definition->sources)->toHaveCount(3)
        ->and($definition->sources[0]->field)->toBe('mobile_phone')
        ->and($definition->sources[0]->type)->toBe(FallbackSourceType::COLUMN)
        ->and($definition->sources[1]->field)->toBe('custom_fields::emergency_phone')
        ->and($definition->sources[1]->relationship)->toBe('household')
        ->and($definition->sources[2]->type)->toBe(FallbackSourceType::LITERAL)
        ->and($definition->sources[2]->literal)->toBe('N/A')
        ->and($definition->treatBlankAsMissing)->toBeTrue();
});

// Reports saved while the source object still carried aggregate_function and
// label keys must keep hydrating now that those slots are gone.
test('a source persisted with keys the object no longer declares still hydrates', function (): void {
    $definition = FallbackDefinition::from([
        'sources' => [[
            'type' => 'column',
            'field' => 'title',
            'relationship' => null,
            'aggregate_function' => null,
            'label' => null,
        ]],
        'treat_blank_as_missing' => true,
    ]);

    expect($definition->sources)->toHaveCount(1)
        ->and($definition->sources[0]->field)->toBe('title');
});

test('preserves source order through a serialize round trip', function (): void {
    $definition = FallbackDefinition::from([
        'sources' => [
            ['type' => 'column', 'field' => 'first'],
            ['type' => 'column', 'field' => 'second'],
            ['type' => 'column', 'field' => 'third'],
        ],
    ]);

    $rehydrated = FallbackDefinition::from($definition->toArray());

    expect($rehydrated->sources->toCollection()->pluck('field')->all())
        ->toBe(['first', 'second', 'third']);
});

test('defaults treatBlankAsMissing to true when the key is absent', function (): void {
    $definition = FallbackDefinition::from([
        'sources' => [['type' => 'column', 'field' => 'a']],
    ]);

    expect($definition->treatBlankAsMissing)->toBeTrue();
});

test('honours treatBlankAsMissing false', function (): void {
    $definition = FallbackDefinition::from([
        'sources' => [['type' => 'column', 'field' => 'a']],
        'treat_blank_as_missing' => false,
    ]);

    expect($definition->treatBlankAsMissing)->toBeFalse();
});

test('defaults a source type to column', function (): void {
    $definition = FallbackDefinition::from([
        'sources' => [['field' => 'a']],
    ]);

    expect($definition->sources[0]->type)->toBe(FallbackSourceType::COLUMN)
        ->and($definition->sources[0]->isLiteral())->toBeFalse();
});

test('column data carries a fallback definition', function (): void {
    $column = ColumnData::from([
        'field' => 'fb_abc123',
        'label' => 'Contact Phone',
        'type' => ColumnType::TEXT->value,
        'classification' => ColumnClassification::FALLBACK->value,
        'fallback' => [
            'sources' => [['type' => 'column', 'field' => 'mobile_phone']],
        ],
    ]);

    expect($column->classification)->toBe(ColumnClassification::FALLBACK)
        ->and($column->fallback)->toBeInstanceOf(FallbackDefinition::class)
        ->and($column->fallback->sources[0]->field)->toBe('mobile_phone');
});

test('legacy columns without a fallback key hydrate with null', function (): void {
    $column = ColumnData::from([
        'field' => 'name',
        'label' => 'Name',
        'type' => ColumnType::TEXT->value,
    ]);

    expect($column->fallback)->toBeNull();
});
