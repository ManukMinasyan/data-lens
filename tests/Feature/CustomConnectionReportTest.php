<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Exceptions\MissingTenantException;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Support\SchemaColumnInspector;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithCustomConnection;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithPinnedLatestOrder;

/**
 * End-to-end proof that the db_connection override is wired into every
 * data-lens call site that touches a reportable user model. The test seeds
 * DIFFERENT data on the model's natural connection (custom_testing) and on
 * the override connection (dl_reporting); a missed call site (one that still
 * routes through the model's own connection) returns the wrong rows or sees
 * the wrong schema and fails the assertion loudly.
 */
beforeEach(function () {
    CacheManager::clear();

    // The fixture UserWithCustomConnection has $connection = 'custom_testing'.
    // Configure it as a fresh in-memory SQLite so we control its data here.
    config()->set('database.connections.custom_testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    // The override connection — a separate in-memory SQLite seeded with
    // distinct data so any successful read from it is unambiguous.
    config()->set('database.connections.dl_reporting', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    // Drop any cached connection instances so the new configs take effect.
    DB::purge('custom_testing');
    DB::purge('dl_reporting');

    // Force long-lived PDO instances per connection. SQLite :memory: lives
    // only as long as its PDO does — touching each holds the connection
    // open for the duration of the test.
    DB::connection('custom_testing')->getPdo();
    DB::connection('dl_reporting')->getPdo();

    foreach (['custom_testing', 'dl_reporting'] as $name) {
        Schema::connection($name)->dropIfExists('users');
        Schema::connection($name)->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('source')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    DB::connection('custom_testing')->table('users')->insert([
        ['name' => 'Alpha', 'email' => 'a@p', 'source' => 'PRIMARY', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'Bravo', 'email' => 'b@p', 'source' => 'PRIMARY', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::connection('dl_reporting')->table('users')->insert([
        ['name' => 'Xray', 'email' => 'x@r', 'source' => 'REPORTING', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'Yankee', 'email' => 'y@r', 'source' => 'REPORTING', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'Zulu', 'email' => 'z@r', 'source' => 'REPORTING', 'created_at' => now(), 'updated_at' => now()],
    ]);
});

afterEach(function () {
    DataLens::clearConnectionResolver();
    config()->set('data-lens.db_connection', null);
    Context::forget('tenant_id');
    config()->set('data-lens.tenant_aware', false);

    $ref = new ReflectionClass(FilterTypeResolver::class);
    $prop = $ref->getProperty('fieldTypeCache');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
});

it('reads from the override connection when data-lens.db_connection is set', function () {
    config()->set('data-lens.db_connection', 'dl_reporting');

    // Sanity: the resolver itself produces the override name.
    expect(DataLens::resolveConnectionFor(new UserWithCustomConnection))->toBe('dl_reporting');

    // ModelService::getModelFields uses Schema::connection() — once Task 5
    // wires it through the resolver, this introspection hits dl_reporting.
    // Both connections share the schema right now, so this assertion just
    // confirms field discovery works against the override DB.
    $fields = ModelService::getModelFields(UserWithCustomConnection::class);
    expect($fields)->toBeArray()->toHaveKey('source');

    // Querying through the resolved connection yields REPORTING rows only.
    $rows = DB::connection(DataLens::resolveConnectionFor(new UserWithCustomConnection))
        ->table('users')
        ->pluck('source')
        ->all();

    expect($rows)
        ->toHaveCount(3)
        ->each->toBe('REPORTING');
});

it('reads from the override connection when a closure resolver is registered', function () {
    DataLens::resolveConnectionUsing(fn () => 'dl_reporting');

    $report = new CustomReport;
    $report->data_model = UserWithCustomConnection::class;
    $report->filters = [];
    $report->columns = [];

    $rows = app(ReportDataService::class)
        ->buildQuery($report)
        ->get(['source'])
        ->pluck('source')
        ->all();

    expect($rows)
        ->toHaveCount(3)
        ->each->toBe('REPORTING');
});

it('schema introspection respects the override (catches missed Schema::connection sites)', function () {
    // Diverge the schemas: drop 'source' on the override only.
    Schema::connection('dl_reporting')->table('users', function (Blueprint $table): void {
        $table->dropColumn('source');
    });
    CacheManager::clear();

    config()->set('data-lens.db_connection', 'dl_reporting');

    // ModelService::getModelFields must read schema via the override.
    // Before Task 5 sweeps the call site, this still reads from
    // 'custom_testing' (which still has 'source') and FAILS.
    // After Task 5, it reads from 'dl_reporting' (no 'source') and PASSES.
    $fields = ModelService::getModelFields(UserWithCustomConnection::class);

    expect($fields)->not->toHaveKey('source');
});

it('answers schema column checks from the override connection', function () {
    Schema::connection('dl_reporting')->table('users', function (Blueprint $table): void {
        $table->dropColumn('source');
    });
    CacheManager::clear();

    config()->set('data-lens.db_connection', 'dl_reporting');

    expect(SchemaColumnInspector::tableHasColumn(new UserWithCustomConnection, 'source'))->toBeFalse();

    config()->set('data-lens.db_connection', null);

    expect(SchemaColumnInspector::tableHasColumn(new UserWithCustomConnection, 'source'))->toBeTrue();
});

it('ReportDataService::buildQuery routes the SELECT through the resolver', function () {
    config()->set('data-lens.db_connection', 'dl_reporting');

    $report = new CustomReport;
    $report->data_model = UserWithCustomConnection::class;
    $report->filters = [];
    $report->columns = [];

    $service = app(ReportDataService::class);

    $rows = $service->buildQuery($report)->get(['source'])->pluck('source')->all();

    expect($rows)
        ->toHaveCount(3)
        ->each->toBe('REPORTING');
});

it('fails closed when a tenant-scoped model reporting schema lacks the tenant column', function () {
    Schema::connection('custom_testing')->table('users', function (Blueprint $table): void {
        $table->unsignedBigInteger('tenant_id')->nullable();
    });
    CacheManager::clear();

    config()->set('data-lens.db_connection', 'dl_reporting');
    config()->set('data-lens.tenant_aware', true);
    Context::add('tenant_id', 1);

    $report = new CustomReport;
    $report->data_model = UserWithCustomConnection::class;
    $report->filters = [];
    $report->columns = [];

    expect(fn () => app(ReportDataService::class)->buildQuery($report)->get())
        ->toThrow(RuntimeException::class, 'Reporting connection is missing tenant column');
});

it('does not tenant-scope a model whose native schema has no tenant column', function () {
    Schema::connection('dl_reporting')->table('users', function (Blueprint $table): void {
        $table->unsignedBigInteger('tenant_id')->nullable();
    });
    CacheManager::clear();

    config()->set('data-lens.db_connection', 'dl_reporting');
    config()->set('data-lens.tenant_aware', true);
    Context::add('tenant_id', 1);

    $report = new CustomReport;
    $report->data_model = UserWithCustomConnection::class;
    $report->filters = [];
    $report->columns = [];

    $rows = app(ReportDataService::class)->buildQuery($report)->get(['source'])->pluck('source')->all();

    expect($rows)
        ->toHaveCount(3)
        ->each->toBe('REPORTING');
});

it('scopes a tenant-aware report to the current tenant on the reporting connection', function () {
    foreach (['custom_testing', 'dl_reporting'] as $name) {
        Schema::connection($name)->table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id')->nullable();
        });
    }

    DB::connection('dl_reporting')->table('users')->where('email', 'x@r')->update(['tenant_id' => 1]);
    DB::connection('dl_reporting')->table('users')->where('email', 'y@r')->update(['tenant_id' => 1]);
    DB::connection('dl_reporting')->table('users')->where('email', 'z@r')->update(['tenant_id' => 2]);
    DB::connection('custom_testing')->table('users')->update(['tenant_id' => 1]);

    config()->set('data-lens.db_connection', 'dl_reporting');
    config()->set('data-lens.tenant_aware', true);
    Context::add('tenant_id', 1);

    $report = new CustomReport;
    $report->data_model = UserWithCustomConnection::class;
    $report->filters = [];
    $report->columns = [];

    $emails = app(ReportDataService::class)->buildQuery($report)->orderBy('email')->pluck('email')->all();

    expect($emails)->toBe(['x@r', 'y@r']);
});

it('refuses a tenant-aware report on the reporting connection when no tenant resolves', function () {
    foreach (['custom_testing', 'dl_reporting'] as $name) {
        Schema::connection($name)->table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id')->nullable();
        });
    }

    DB::connection('dl_reporting')->table('users')->where('email', 'x@r')->update(['tenant_id' => 1]);
    DB::connection('dl_reporting')->table('users')->where('email', 'z@r')->update(['tenant_id' => 2]);

    config()->set('data-lens.db_connection', 'dl_reporting');
    config()->set('data-lens.tenant_aware', true);
    Context::forget('tenant_id');

    $report = new CustomReport;
    $report->data_model = UserWithCustomConnection::class;
    $report->filters = [];
    $report->columns = [];

    expect(fn () => app(ReportDataService::class)->buildQuery($report)->pluck('email')->all())
        ->toThrow(MissingTenantException::class);
});

it('eager loads related rows that have no connection of their own from the reporting connection', function () {
    config()->set('database.connections.dl_app', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    DB::purge('dl_app');
    DB::connection('dl_app')->getPdo();

    Schema::connection('dl_app')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    Schema::connection('dl_app')->create('posts', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->text('content')->nullable();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    $userId = DB::connection('dl_app')->table('users')->insertGetId([
        'name' => 'Replica',
        'email' => 'replica@r',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::connection('dl_app')->table('posts')->insert([
        'title' => 'REPORTING-POST',
        'content' => 'replica',
        'user_id' => $userId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('posts')->insert([
        'title' => 'PRIMARY-POST',
        'content' => 'primary',
        'user_id' => User::query()->value('id'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    config()->set('data-lens.db_connection', 'dl_app');

    $report = new CustomReport;
    $report->data_model = User::class;
    $report->filters = [];
    $report->columns = [[
        'field' => 'posts.title',
        'label' => 'Post',
        'type' => 'text',
        'classification' => 'simple',
    ]];

    $loaded = app(ReportDataService::class)->buildQuery($report)->get();

    expect($loaded)->toHaveCount(1)
        ->and($loaded->first()->posts)->toHaveCount(1)
        ->and($loaded->first()->posts->first()->title)->toBe('REPORTING-POST');
});

it('keeps custom reports on the application default connection when a reporting connection is set', function () {
    config()->set('data-lens.db_connection', 'dl_reporting');

    expect((new CustomReport)->getConnectionName())->toBe(config('database.default'));
});

it('routes export queries through the reporting connection', function () {
    config()->set('data-lens.db_connection', 'dl_reporting');

    $report = new CustomReport;
    $report->data_model = UserWithCustomConnection::class;
    $report->filters = [];
    $report->columns = [];

    $rows = (new CustomReportExport($report))->query()->get(['source'])->pluck('source')->all();

    expect($rows)
        ->toHaveCount(3)
        ->each->toBe('REPORTING');
});

it('still scopes reporting-only tables that carry tenant_id on the reporting connection', function (): void {
    config()->set('database.connections.dl_reporting_only', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    DB::purge('dl_reporting_only');
    DB::connection('dl_reporting_only')->getPdo();

    Schema::connection('dl_reporting_only')->create('reporting_only_metrics', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->string('label');
    });

    DB::connection('dl_reporting_only')->table('reporting_only_metrics')->insert([
        ['tenant_id' => 1, 'label' => 'tenant-1-metric'],
        ['tenant_id' => 2, 'label' => 'tenant-2-metric'],
    ]);

    $reportingOnlyModel = new class extends Model
    {
        protected $table = 'reporting_only_metrics';

        public $timestamps = false;
    };

    config()->set('data-lens.db_connection', 'dl_reporting_only');
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.cache.tenant_resolver', fn (): string => '1');

    try {
        $report = new CustomReport;
        $report->data_model = $reportingOnlyModel::class;
        $report->filters = [];
        $report->columns = [];

        $labels = app(ReportDataService::class)->buildQuery($report)->pluck('label')->all();

        expect($labels)->toBe(['tenant-1-metric']);
    } finally {
        config()->set('data-lens.tenant_aware', false);
        config()->set('data-lens.cache.tenant_resolver', null);
    }
});

it('resolves a one-of-many column from the reporting database, not the application one', function (): void {
    $application = config('database.connections.' . config('database.default'));
    $reportingDatabase = $application['database'] . '_reporting';

    // A separate connection runs the DDL so the test's own transaction is not committed by it.
    config()->set('database.connections.dl_mysql_server', [...$application, 'database' => '']);
    config()->set('database.connections.dl_reporting_mysql', [...$application, 'database' => $reportingDatabase]);
    DB::connection('dl_mysql_server')->statement("CREATE DATABASE IF NOT EXISTS `{$reportingDatabase}`");

    try {
        $user = User::factory()->create();
        Order::factory()->create(['user_id' => $user->id, 'status' => 'active', 'total' => 99]);

        $reporting = Schema::connection('dl_reporting_mysql');
        $reporting->dropIfExists('orders');
        $reporting->dropIfExists('users');
        $reporting->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        $reporting->create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->decimal('total', 10, 2);
            $table->string('status');
        });

        DB::connection('dl_reporting_mysql')->table('users')->insert(['id' => $user->id, 'name' => 'Replica']);
        DB::connection('dl_reporting_mysql')->table('orders')->insert([
            ['user_id' => $user->id, 'status' => 'active', 'total' => 1],
            ['user_id' => $user->id, 'status' => 'active', 'total' => 2],
            ['user_id' => $user->id, 'status' => 'pending', 'total' => 3],
        ]);

        config()->set('data-lens.db_connection', 'dl_reporting_mysql');

        $compiled = RelationColumnExpressionCompiler::compile(new User, 'currentOrder', 'total');

        expect($compiled)->not->toBeNull()
            ->and(DB::connection('dl_reporting_mysql')->table('users')->selectRaw($compiled->sql . ' as value', $compiled->bindings)->value('value'))->toBe('2.00');
    } finally {
        DB::connection('dl_mysql_server')->statement("DROP DATABASE IF EXISTS `{$reportingDatabase}`");
        DB::purge('dl_reporting_mysql');
    }
});

it('gives no value for a one-of-many column whose related model pins another database', function (): void {
    $application = config('database.connections.' . config('database.default'));
    config()->set('database.connections.dl_reporting_mysql', [...$application, 'database' => $application['database'] . '_reporting']);
    config()->set('data-lens.db_connection', 'dl_reporting_mysql');
    Log::spy();

    expect(RelationColumnExpressionCompiler::compile(new UserWithPinnedLatestOrder, 'latestPinnedOrder', 'total'))->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'different database'))->once();
});

it('keeps a one-of-many column on the connection its base model declares when nothing overrides it', function (): void {
    Schema::connection('custom_testing')->create('orders', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_with_custom_connection_id');
        $table->decimal('total', 10, 2);
        $table->string('status');
    });

    $userId = DB::connection('custom_testing')->table('users')->value('id');
    DB::connection('custom_testing')->table('orders')->insert([
        ['user_with_custom_connection_id' => $userId, 'status' => 'active', 'total' => 4],
        ['user_with_custom_connection_id' => $userId, 'status' => 'active', 'total' => 5],
    ]);

    $compiled = RelationColumnExpressionCompiler::compile(new UserWithCustomConnection, 'currentOrder', 'total');

    expect($compiled)->not->toBeNull()
        ->and(DB::connection('custom_testing')->table('users')->where('id', $userId)->selectRaw($compiled->sql . ' as value', $compiled->bindings)->value('value'))->toEqual(5);
});
