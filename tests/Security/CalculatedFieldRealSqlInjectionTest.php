<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    // Create temporary test tables in the actual test database (MySQL/Postgres)
    Schema::create('test_users', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
    });

    Schema::create('test_products', function ($table) {
        $table->id();
        $table->string('name');
        $table->integer('price');
    });

    // Insert some data
    DB::table('test_users')->insert([
        'name' => 'admin',
        'email' => 'admin@example.com',
        'password' => 'secret123',
    ]);

    DB::table('test_products')->insert([
        'name' => 'Laptop',
        'price' => 1000,
    ]);
});

afterEach(function () {
    // Drop the temporary tables
    Schema::dropIfExists('test_users');
    Schema::dropIfExists('test_products');
});

it('prevents SQL injection via UNION SELECT in constant operands', function () {
    // Malicious payload attempting to extract passwords via UNION SELECT
    $maliciousPayload = '1) UNION SELECT password FROM test_users --';

    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: $maliciousPayload,
        leftOperandType: 'column',
        rightOperandType: 'constant'
    );

    // With our fix, this should throw an exception when trying to convert to SQL
    expect(fn () => $expression->toSqlExpression(['price' => 'test_products.price']))
        ->toThrow(InvalidArgumentException::class, 'Constant operands in calculated fields must be numeric values');
});

it('prevents SQL injection via subquery in constant operands', function () {
    // Malicious payload attempting to use subquery
    $maliciousPayload = '(SELECT password FROM test_users LIMIT 1)';

    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: $maliciousPayload,
        leftOperandType: 'column',
        rightOperandType: 'constant'
    );

    // With our fix, this should throw an exception when trying to convert to SQL
    expect(fn () => $expression->toSqlExpression(['price' => 'test_products.price']))
        ->toThrow(InvalidArgumentException::class, 'Constant operands in calculated fields must be numeric values');
});

it('allows valid numeric constant operands', function () {
    // Valid numeric payload should work
    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::ADD,
        rightOperand: '100',
        leftOperandType: 'column',
        rightOperandType: 'constant'
    );

    $sql = $expression->toSqlExpression(['price' => 'test_products.price']);

    expect($sql)->toBe('(test_products.price) + (100)');

    // Actually execute the query to ensure it works
    $result = DB::table('test_products')->selectRaw("{$sql} as calculated_price")->first();
    expect((float) $result->calculated_price)->toBe(1100.0);
});

it('allows valid decimal constant operands', function () {
    // Valid decimal payload should work
    $expression = new CalculatedFieldExpression(
        leftOperand: 'price',
        operation: CalculatedFieldOperation::MULTIPLY,
        rightOperand: '1.5',
        leftOperandType: 'column',
        rightOperandType: 'constant'
    );

    $sql = $expression->toSqlExpression(['price' => 'test_products.price']);

    expect($sql)->toBe('(test_products.price) * (1.5)');

    // Actually execute the query to ensure it works
    $result = DB::table('test_products')->selectRaw("{$sql} as calculated_price")->first();
    expect((float) $result->calculated_price)->toBe(1500.0);
});
