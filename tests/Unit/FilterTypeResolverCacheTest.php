<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithCustomConnection;

beforeEach(function () {
    CacheManager::clear();

    $ref = new ReflectionClass(FilterTypeResolver::class);
    $prop = $ref->getProperty('fieldTypeCache');
    $prop->setAccessible(true);
    $prop->setValue(null, []);

    $customMappingsProp = $ref->getProperty('customMappings');
    $customMappingsProp->setAccessible(true);
    $customMappingsProp->setValue(null, []);

    config()->set('database.connections.custom_testing', [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]);
    config()->set('database.connections.dl_reporting', [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]);
    DB::purge('custom_testing');
    DB::purge('dl_reporting');
    DB::connection('custom_testing')->getPdo();
    DB::connection('dl_reporting')->getPdo();

    Schema::connection('custom_testing')->dropIfExists('users');
    Schema::connection('custom_testing')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->softDeletes();
        $table->timestamps();
    });

    Schema::connection('dl_reporting')->dropIfExists('users');
    Schema::connection('dl_reporting')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->integer('name');
        $table->softDeletes();
        $table->timestamps();
    });
});

afterEach(function () {
    DataLens::clearConnectionResolver();
    config()->set('data-lens.db_connection', null);

    $ref = new ReflectionClass(FilterTypeResolver::class);
    $prop = $ref->getProperty('fieldTypeCache');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
});

it('does not reuse the implicit-default filter cache for a connection named default', function () {
    expect(config('database.default'))->not->toBe('default');

    config()->set('database.connections.default', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    DB::purge('default');
    DB::connection('default')->getPdo();

    Schema::connection('default')->dropIfExists('users');
    Schema::connection('default')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->integer('nickname');
    });

    config()->set('data-lens.db_connection', null);
    $implicitType = FilterTypeResolver::resolve('nickname', User::class);

    config()->set('data-lens.db_connection', 'default');
    $namedDefaultType = FilterTypeResolver::resolve('nickname', User::class);

    expect($implicitType)->toBe(FilterType::TEXT)
        ->and($namedDefaultType)->toBe(FilterType::NUMBER);
});

it('isolates FilterTypeResolver cache between resolved connections', function () {
    config()->set('data-lens.db_connection', null);
    $primaryType = FilterTypeResolver::resolve('name', UserWithCustomConnection::class);

    config()->set('data-lens.db_connection', 'dl_reporting');
    $reportingType = FilterTypeResolver::resolve('name', UserWithCustomConnection::class);

    expect($reportingType)->not->toBe($primaryType);
});

it('guesses a filter type when the model class no longer exists', function () {
    expect(FilterTypeResolver::resolve('shipped_at', 'App\\Models\\DeletedReportModel'))
        ->toBe(FilterType::DATE);
});
