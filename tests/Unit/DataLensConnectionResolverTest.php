<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithCustomConnection;

afterEach(function () {
    DataLens::clearConnectionResolver();
    config()->set('data-lens.db_connection', null);
});

describe('DataLens::resolveConnectionFor', function () {
    test('resolvedConnectionName uses the application default when the model has none', function () {
        expect(DataLens::resolvedConnectionName(new User))->toBe((string) config('database.default'));
    });

    test('returns the model connection by default when no resolver and no config', function () {
        config()->set('data-lens.db_connection', null);

        $model = new UserWithCustomConnection;

        expect(DataLens::resolveConnectionFor($model))->toBe('custom_testing');
    });

    test('returns the config string when set and no resolver registered', function () {
        config()->set('data-lens.db_connection', 'reporting');

        $model = new User;

        expect(DataLens::resolveConnectionFor($model))->toBe('reporting');
    });

    test('returns the resolver result when registered and returns a non-null string', function () {
        config()->set('data-lens.db_connection', null);

        DataLens::resolveConnectionUsing(fn (Model $model): string => 'from_resolver');

        $model = new User;

        expect(DataLens::resolveConnectionFor($model))->toBe('from_resolver');
    });

    test('resolver returning null falls through to config string', function () {
        config()->set('data-lens.db_connection', 'config_fallback');

        DataLens::resolveConnectionUsing(fn (Model $model): ?string => null);

        $model = new User;

        expect(DataLens::resolveConnectionFor($model))->toBe('config_fallback');
    });

    test('resolver returning null with no config falls through to model connection', function () {
        config()->set('data-lens.db_connection', null);

        DataLens::resolveConnectionUsing(fn (Model $model): ?string => null);

        $model = new UserWithCustomConnection;

        expect(DataLens::resolveConnectionFor($model))->toBe('custom_testing');
    });

    test('registered resolver takes precedence over config string', function () {
        config()->set('data-lens.db_connection', 'config_value');

        DataLens::resolveConnectionUsing(fn (Model $model): string => 'resolver_value');

        $model = new User;

        expect(DataLens::resolveConnectionFor($model))->toBe('resolver_value');
    });

    test('whitespace-only config is treated as unset and falls through', function () {
        config()->set('data-lens.db_connection', '   ');

        $model = new UserWithCustomConnection;

        expect(DataLens::resolveConnectionFor($model))->toBe('custom_testing');
    });

    test('surrounding whitespace is trimmed from a config connection name', function () {
        config()->set('data-lens.db_connection', '  reporting  ');

        expect(DataLens::resolveConnectionFor(new User))->toBe('reporting');
    });

    test('surrounding whitespace is trimmed from a resolver connection name', function () {
        DataLens::resolveConnectionUsing(fn (Model $model): string => '  reporting  ');

        expect(DataLens::resolveConnectionFor(new User))->toBe('reporting');
    });

    test('whitespace-only resolver result falls through to the model connection', function () {
        config()->set('data-lens.db_connection', null);

        DataLens::resolveConnectionUsing(fn (Model $model): string => '   ');

        expect(DataLens::resolveConnectionFor(new UserWithCustomConnection))->toBe('custom_testing');
    });

    test('empty-string config is treated as unset and falls through', function () {
        config()->set('data-lens.db_connection', '');

        $model = new UserWithCustomConnection;

        expect(DataLens::resolveConnectionFor($model))->toBe('custom_testing');
    });

    test('resolver returning empty string falls through to config/model', function () {
        config()->set('data-lens.db_connection', null);

        DataLens::resolveConnectionUsing(fn (Model $model): string => '');

        $model = new UserWithCustomConnection;

        expect(DataLens::resolveConnectionFor($model))->toBe('custom_testing');
    });

    test('resolver returning a non-string value falls through to config/model', function () {
        config()->set('data-lens.db_connection', 'config_value');

        DataLens::resolveConnectionUsing(fn (Model $model): mixed => 0);

        $model = new User;

        expect(DataLens::resolveConnectionFor($model))->toBe('config_value');
    });

    test('resolver returning false falls through to config/model', function () {
        config()->set('data-lens.db_connection', null);

        DataLens::resolveConnectionUsing(fn (Model $model): mixed => false);

        $model = new UserWithCustomConnection;

        expect(DataLens::resolveConnectionFor($model))->toBe('custom_testing');
    });

    test('exceptions thrown by the registered resolver propagate to the caller', function () {
        DataLens::resolveConnectionUsing(function (Model $model): string {
            throw new RuntimeException('resolver blew up');
        });

        expect(fn () => DataLens::resolveConnectionFor(new User))
            ->toThrow(RuntimeException::class, 'resolver blew up');
    });

    test('keeps Data Lens package models on their own connection even when a reporting connection or resolver is configured', function (): void {
        config()->set('data-lens.db_connection', 'reporting');
        DataLens::resolveConnectionUsing(fn (Model $model): string => 'from_resolver');

        expect(DataLens::resolveConnectionFor(new CustomReport))->toBe((new CustomReport)->getConnectionName())
            ->and(DataLens::resolveConnectionFor(new CustomReportSummary))->toBe((new CustomReportSummary)->getConnectionName());
    });
});
