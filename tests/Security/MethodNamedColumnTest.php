<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithSideEffectMethod;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

function plainColumn(string $field): array
{
    return ['field' => $field, 'label' => $field, 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value];
}

it('drops a plain column named after a relation instead of dumping the related model', function (): void {
    $user = User::factory()->create(['password' => 'SECRET-HASH-123']);
    Order::factory()->create(['user_id' => $user->id]);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
        'data_model' => Order::class,
        'columns' => [plainColumn('user')],
    ]);

    expect(TableColumnBuilder::keptColumnData($report)->pluck('field')->all())->toBe([])
        ->and(json_encode(app(ReportDataService::class)->getAllData($report)->all()))->not->toContain('SECRET-HASH-123');
});

it('never runs a model method named by a plain column', function (): void {
    UserWithSideEffectMethod::$approveCalls = 0;
    $user = User::factory()->create();

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
        'data_model' => UserWithSideEffectMethod::class,
        'columns' => [plainColumn('name'), plainColumn('approve')],
    ]);

    app(ReportDataService::class)->getAllData($report);

    expect(UserWithSideEffectMethod::$approveCalls)->toBe(0)
        ->and(TableColumnBuilder::keptColumnData($report)->pluck('field')->all())->toBe(['name']);
});

it('keeps schema columns and accessors that share a name with a method', function (): void {
    expect(ModelService::fieldInvokesModelMethod(UserWithSideEffectMethod::class, 'name'))->toBeFalse()
        ->and(ModelService::fieldInvokesModelMethod(UserWithSideEffectMethod::class, 'displayName'))->toBeFalse()
        ->and(ModelService::fieldInvokesModelMethod(UserWithSideEffectMethod::class, 'approve'))->toBeTrue()
        ->and(ModelService::fieldInvokesModelMethod(Order::class, 'user'))->toBeTrue();
});

it('keeps a schema column that shares a method name when the allowlist spells it in another case', function (): void {
    config()->set('data-lens.included_columns', ['global' => ['id', 'NAME', 'EMAIL'], 'models' => []]);

    $report = CustomReport::factory()->create([
        'creator_id' => User::factory()->create()->id,
        'data_model' => UserWithSideEffectMethod::class,
        'columns' => [plainColumn('name'), plainColumn('email')],
    ]);

    expect(ModelService::fieldInvokesModelMethod(UserWithSideEffectMethod::class, 'email'))->toBeFalse()
        ->and(TableColumnBuilder::keptColumnData($report)->pluck('field')->all())->toBe(['name', 'email']);
});

it('drops a case variant of a column that getAttribute() would resolve to a method', function (): void {
    expect(ModelService::fieldInvokesModelMethod(UserWithSideEffectMethod::class, 'EMAIL'))->toBeTrue();
});

it('reads the columns of the connection that is default now, not of an earlier one', function (): void {
    config()->set('database.connections.dl_reporting', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::purge('dl_reporting');
    Schema::connection('dl_reporting')->create('orders', function (Blueprint $table): void {
        $table->id();
        $table->string('user');
    });

    expect(ModelService::fieldInvokesModelMethod(Order::class, 'user'))->toBeTrue();

    $default = config('database.default');
    config()->set('database.default', 'dl_reporting');

    try {
        expect(ModelService::fieldInvokesModelMethod(Order::class, 'user'))->toBeFalse();
    } finally {
        config()->set('database.default', $default);
    }
});

it('drops a plain column named after a dynamic relation', function (): void {
    Order::resolveRelationUsing('buyer', fn (Order $order) => $order->belongsTo(User::class, 'user_id'));

    try {
        expect(ModelService::fieldInvokesModelMethod(Order::class, 'buyer'))->toBeTrue();
    } finally {
        (new ReflectionProperty(Model::class, 'relationResolvers'))->setValue(null, []);
    }
});
