<?php

declare(strict_types=1);

use Padmission\DataLens\Data\Filters\FieldExpressionContent;

test('a field-source condition persists value_field and clears value', function (): void {
    $content = FieldExpressionContent::from([
        'field' => 'created_at',
        'operator' => 'on_or_after',
        'value_source' => 'field',
        'value_field' => 'updated_at',
        'value' => null,
    ]);

    expect($content->toArray())->toMatchArray([
        'value_source' => 'field',
        'value_field' => 'updated_at',
    ]);
    expect($content->value)->toBeNull();
});

test('a dynamic-source condition persists value_dynamic', function (): void {
    $content = FieldExpressionContent::from([
        'field' => 'created_at',
        'operator' => 'on_or_after',
        'value_source' => 'dynamic',
        'value_dynamic' => 'current_accounting_period',
    ]);

    expect($content->toArray())->toMatchArray([
        'value_source' => 'dynamic',
        'value_dynamic' => 'current_accounting_period',
    ]);
});
