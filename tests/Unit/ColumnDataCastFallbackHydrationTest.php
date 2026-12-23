<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Padmission\DataLens\Casts\ColumnDataCast;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Models\CustomReport;

/**
 * The `fallback` input is hidden on every column row, not just fallback ones, so
 * a plain simple column is stored with `fallback: []`. FallbackDefinition declares
 * no default for `sources`, so hydrating an empty array throws CannotCreateData and
 * takes the entire report down — including reports that use no fallback column at all.
 */
function hydrateColumns(array $columns): Collection
{
    $cast = new ColumnDataCast;

    return collect($cast->get(new CustomReport, 'columns', json_encode($columns), [])->toCollection());
}

function simpleColumnRow(array $overrides = []): array
{
    return array_merge([
        'field' => 'name',
        'label' => 'Name',
        'type' => 'text',
        'classification' => ColumnClassification::SIMPLE->value,
        'relationship' => null,
        'format' => [],
        'calculated_expression' => [],
        'fallback' => [],
    ], $overrides);
}

test('a simple column stored with an empty fallback hydrates instead of throwing', function (): void {
    $columns = hydrateColumns([simpleColumnRow()]);

    expect($columns)->toHaveCount(1)
        ->and($columns->first()->field)->toBe('name')
        ->and($columns->first()->fallback)->toBeNull();
});

test('a report of only non-fallback columns hydrates when every row carries an empty fallback', function (): void {
    $columns = hydrateColumns([
        simpleColumnRow(),
        simpleColumnRow(['field' => 'email', 'label' => 'Email']),
        simpleColumnRow([
            'field' => 'calc_abc123',
            'label' => '10 + 5',
            'classification' => ColumnClassification::CALCULATED->value,
            'calculated_expression' => [
                'leftOperand' => '10',
                'operation' => '+',
                'rightOperand' => '5',
                'leftOperandType' => 'constant',
                'rightOperandType' => 'constant',
            ],
        ]),
    ]);

    expect($columns)->toHaveCount(3)
        ->and($columns->pluck('fallback')->filter())->toBeEmpty();
});

test('an explicit null fallback hydrates the same way an empty array does', function (): void {
    $columns = hydrateColumns([simpleColumnRow(['fallback' => null])]);

    expect($columns->first()->fallback)->toBeNull();
});

test('a configured fallback column still hydrates its sources alongside a simple column', function (): void {
    $columns = hydrateColumns([
        simpleColumnRow(),
        [
            'field' => null,
            'label' => 'Contact',
            'type' => 'text',
            'classification' => ColumnClassification::FALLBACK->value,
            'relationship' => null,
            'format' => [],
            'calculated_expression' => [],
            'fallback' => [
                'sources' => [
                    ['type' => 'column', 'field' => 'phone', 'literal' => null, 'relationship' => null],
                    ['type' => 'literal', 'field' => null, 'literal' => 'No contact on file', 'relationship' => null],
                ],
                'treat_blank_as_missing' => true,
            ],
        ],
    ]);

    $fallbackColumn = $columns->last();

    expect($columns)->toHaveCount(2)
        ->and($columns->first()->fallback)->toBeNull()
        ->and($fallbackColumn->fallback)->not->toBeNull()
        ->and($fallbackColumn->fallback->sources)->toHaveCount(2)
        ->and($fallbackColumn->fallback->sources[0]->field)->toBe('phone')
        ->and($fallbackColumn->fallback->sources[1]->literal)->toBe('No contact on file')
        ->and($fallbackColumn->field)->toStartWith('fb_');
});
