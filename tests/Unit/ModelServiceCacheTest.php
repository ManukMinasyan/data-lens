<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithCustomConnection;

beforeEach(function () {
    CacheManager::clear();

    config()->set('database.connections.custom_testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    config()->set('database.connections.dl_reporting', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    DB::purge('custom_testing');
    DB::purge('dl_reporting');
    DB::connection('custom_testing')->getPdo();
    DB::connection('dl_reporting')->getPdo();

    Schema::connection('custom_testing')->dropIfExists('users');
    Schema::connection('custom_testing')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('source');
        $table->softDeletes();
        $table->timestamps();
    });

    Schema::connection('dl_reporting')->dropIfExists('users');
    Schema::connection('dl_reporting')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        // NOTE: no `source` column on the override connection.
        $table->softDeletes();
        $table->timestamps();
    });
});

afterEach(function () {
    DataLens::clearConnectionResolver();
    config()->set('data-lens.db_connection', null);
});

it('does not reuse the implicit-default field cache for a connection named default', function () {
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
        $table->string('replica_only');
    });

    config()->set('data-lens.db_connection', null);
    $implicitFields = ModelService::getModelFields(User::class);

    config()->set('data-lens.db_connection', 'default');
    $namedDefaultFields = ModelService::getModelFields(User::class);

    expect($implicitFields)->not->toHaveKey('replica_only')
        ->and($namedDefaultFields)->toHaveKey('replica_only');
});

it('isolates getModelFields cache between resolved connections', function () {
    config()->set('data-lens.db_connection', null);
    $primaryFields = ModelService::getModelFields(UserWithCustomConnection::class);
    expect($primaryFields)->toHaveKey('source');

    config()->set('data-lens.db_connection', 'dl_reporting');
    $reportingFields = ModelService::getModelFields(UserWithCustomConnection::class);

    expect($reportingFields)->not->toHaveKey('source');
});
