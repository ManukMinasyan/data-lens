<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\Enums\FilterType;

test('builds a definition with fluent setters and resolves its value', function (): void {
    $definition = DynamicValueDefinition::make('current_accounting_period')
        ->label('Current accounting period')
        ->type(FilterType::DATE)
        ->resolveUsing(fn () => CarbonImmutable::parse('2026-06-01'));

    expect($definition->getName())->toBe('current_accounting_period')
        ->and($definition->getLabel())->toBe('Current accounting period')
        ->and($definition->getType())->toBe(FilterType::DATE)
        ->and($definition->getModels())->toBeNull()
        ->and($definition->resolve()->toDateString())->toBe('2026-06-01');
});

test('appliesToModel is true for all models when forModels is unset', function (): void {
    $definition = DynamicValueDefinition::make('today')->type(FilterType::DATE);

    expect($definition->appliesToModel('App\\Models\\Anything'))->toBeTrue()
        ->and($definition->appliesToModel(null))->toBeTrue();
});

test('appliesToModel respects the forModels allowlist', function (): void {
    $definition = DynamicValueDefinition::make('accounting_period')
        ->type(FilterType::DATE)
        ->forModels(['App\\Models\\Tenancy']);

    expect($definition->appliesToModel('App\\Models\\Tenancy'))->toBeTrue()
        ->and($definition->appliesToModel('App\\Models\\BlogPost'))->toBeFalse();
});

test('resolve returns null when no resolver is set', function (): void {
    expect(DynamicValueDefinition::make('noop')->resolve())->toBeNull();
});

test('resolve isolates a throwing resolver and returns null instead of crashing', function (): void {
    $definition = DynamicValueDefinition::make('boom')
        ->type(FilterType::DATE)
        ->resolveUsing(fn () => throw new RuntimeException('resolver blew up'));

    expect($definition->resolve())->toBeNull();
});
