<?php

declare(strict_types=1);

use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\CurrencyResolver;

beforeEach(function () {
    $reflection = new ReflectionClass(DataLens::class);
    $property = $reflection->getProperty('currencyResolver');
    $property->setAccessible(true);
    $property->setValue(null, null);
});

describe('CurrencyResolver', function () {
    test('returns currency from resolver callback', function () {
        DataLens::setCurrencyResolver(fn () => 'EUR');

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('EUR');
    });

    test('falls back to config when no resolver is set', function () {
        config(['data-lens.currency.default' => 'GBP']);

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('GBP');
    });

    test('falls back to config when resolver returns invalid currency', function () {
        DataLens::setCurrencyResolver(fn () => 'invalid');
        config(['data-lens.currency.default' => 'CAD']);

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('CAD');
    });

    test('falls back to config when resolver returns null', function () {
        DataLens::setCurrencyResolver(fn () => null);
        config(['data-lens.currency.default' => 'JPY']);

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('JPY');
    });

    test('falls back to USD when no resolver and no config', function () {
        config(['data-lens.currency.default' => null]);

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('USD');
    });

    test('rejects lowercase currency codes', function () {
        DataLens::setCurrencyResolver(fn () => 'eur');
        config(['data-lens.currency.default' => 'USD']);

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('USD');
    });

    test('falls back to USD when config value is invalid', function () {
        config(['data-lens.currency.default' => 'bad']);

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('USD');
    });

    test('falls back to USD when config value is empty string', function () {
        config(['data-lens.currency.default' => '']);

        $resolver = app(CurrencyResolver::class);

        expect($resolver->getCurrentCurrency())->toBe('USD');
    });
});
