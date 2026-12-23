<?php

declare(strict_types=1);

use Padmission\DataLens\Data\Filters\FieldExpressionContent;

test('defaults the three value-source fields to null (legacy filters)', function (): void {
    $content = FieldExpressionContent::from([
        'field' => 'created_at',
        'operator' => 'on_or_after',
        'value' => '2025-01-01',
    ]);

    expect($content->valueSource)->toBeNull()
        ->and($content->valueField)->toBeNull()
        ->and($content->valueDynamic)->toBeNull();
});

test('hydrates the three value-source fields from snake_case keys', function (): void {
    $content = FieldExpressionContent::from([
        'field' => 'created_at',
        'operator' => 'on_or_after',
        'value_source' => 'dynamic',
        'value_field' => null,
        'value_dynamic' => 'current_accounting_period',
    ]);

    expect($content->valueSource)->toBe('dynamic')
        ->and($content->valueDynamic)->toBe('current_accounting_period');

    expect($content->toArray())->toMatchArray([
        'value_source' => 'dynamic',
        'value_dynamic' => 'current_accounting_period',
    ]);
});
