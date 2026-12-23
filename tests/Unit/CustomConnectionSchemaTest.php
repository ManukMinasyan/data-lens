<?php

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ColumnTypeResolver;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithCustomConnection;

beforeEach(function () {
    CacheManager::clear();

    config()->set('database.connections.custom_testing', config('database.connections.testing'));
});

afterEach(function () {
    DataLens::clearConnectionResolver();
});

it('resolves model fields using the model custom database connection', function () {
    $fields = ModelService::getModelFields(UserWithCustomConnection::class);

    expect($fields)
        ->toBeArray()
        ->toHaveKey('id')
        ->toHaveKey('name')
        ->toHaveKey('email');
});

it('resolves filter types using the model custom database connection', function () {
    $filterType = FilterTypeResolver::resolve('name', UserWithCustomConnection::class);

    expect($filterType)->not->toBeNull();
});

it('resolves column types using the model custom database connection', function () {
    $columnType = ColumnTypeResolver::resolve(UserWithCustomConnection::class, 'name');

    expect($columnType)->not->toBeNull();
});

it('resolves filter types through the model instance it is given', function () {
    (new ReflectionProperty(FilterTypeResolver::class, 'fieldTypeCache'))->setValue(null, []);
    $given = new User;
    $resolvedFor = [];
    DataLens::resolveConnectionUsing(function (Model $model) use (&$resolvedFor): ?string {
        $resolvedFor[] = $model;

        return null;
    });

    FilterTypeResolver::resolve('name', $given);

    expect($resolvedFor)->not->toBeEmpty()
        ->and(collect($resolvedFor)->every(fn (Model $model): bool => $model === $given))->toBeTrue();
});

it('resolves model fields through the model instance it is given', function () {
    $given = new User;
    $resolvedFor = [];
    DataLens::resolveConnectionUsing(function (Model $model) use (&$resolvedFor): ?string {
        $resolvedFor[] = $model;

        return null;
    });

    ModelService::getModelFields($given);

    expect($resolvedFor)->not->toBeEmpty()
        ->and(collect($resolvedFor)->every(fn (Model $model): bool => $model === $given))->toBeTrue();
});
