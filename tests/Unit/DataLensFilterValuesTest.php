<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;

beforeEach(fn () => DataLens::resetFilterValues());
afterEach(fn () => DataLens::resetFilterValues());

test('ships built-in date values out of the box', function (): void {
    $values = DataLens::getFilterValues();

    expect($values)->toHaveKeys(['today', 'start_of_current_month', 'end_of_current_month'])
        ->and($values['today']->getType())->toBe(FilterType::DATE);
});

test('registers a host dynamic value and retrieves it by name', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('current_accounting_period')
            ->label('Current accounting period')
            ->type(FilterType::DATE)
            ->resolveUsing(fn () => CarbonImmutable::parse('2026-06-01'))
    );

    $definition = DataLens::getFilterValue('current_accounting_period');

    expect($definition)->not->toBeNull()
        ->and($definition->resolve()->toDateString())->toBe('2026-06-01');
});

test('a host registration overrides a built-in of the same name', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('today')->type(FilterType::DATE)->resolveUsing(fn () => 'overridden')
    );

    expect(DataLens::getFilterValue('today')->resolve())->toBe('overridden');
});

test('getFilterValue returns null for an unknown name', function (): void {
    expect(DataLens::getFilterValue('does_not_exist'))->toBeNull();
});
