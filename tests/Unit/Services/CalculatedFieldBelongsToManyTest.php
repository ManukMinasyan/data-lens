<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;

uses(RefreshDatabase::class);

// Test models for BelongsToMany + CalculatedField testing
class CfBtmHold extends Model
{
    protected $table = 'cf_btm_holds';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function transactions(): BelongsToMany
    {
        return $this->belongsToMany(CfBtmTransaction::class, 'cf_btm_hold_transaction', 'hold_id', 'transaction_id')
            ->withPivot('processing_amount');
    }
}

class CfBtmTransaction extends Model
{
    protected $table = 'cf_btm_transactions';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function holds(): BelongsToMany
    {
        return $this->belongsToMany(CfBtmHold::class, 'cf_btm_hold_transaction', 'transaction_id', 'hold_id');
    }
}

beforeEach(function () {
    Schema::create('cf_btm_holds', function ($table) {
        $table->id();
        $table->string('status')->default('pending');
        $table->decimal('amount', 10, 2)->default(0);
    });

    Schema::create('cf_btm_transactions', function ($table) {
        $table->id();
        $table->decimal('processing_amount', 10, 2)->default(0);
        $table->string('type')->default('payment');
    });

    Schema::create('cf_btm_hold_transaction', function ($table) {
        $table->id();
        $table->unsignedBigInteger('hold_id');
        $table->unsignedBigInteger('transaction_id');
        $table->decimal('processing_amount', 10, 2)->default(0);
    });

    // Seed test data
    CfBtmHold::insert([
        ['status' => 'active', 'amount' => 100],
        ['status' => 'released', 'amount' => 200],
    ]);

    CfBtmTransaction::insert([
        ['processing_amount' => 50, 'type' => 'payment'],
        ['processing_amount' => 75, 'type' => 'refund'],
        ['processing_amount' => 30, 'type' => 'payment'],
    ]);

    DB::table('cf_btm_hold_transaction')->insert([
        ['hold_id' => 1, 'transaction_id' => 1, 'processing_amount' => 50],
        ['hold_id' => 1, 'transaction_id' => 2, 'processing_amount' => 75],
        ['hold_id' => 2, 'transaction_id' => 3, 'processing_amount' => 30],
    ]);
});

afterEach(function () {
    Schema::dropIfExists('cf_btm_hold_transaction');
    Schema::dropIfExists('cf_btm_transactions');
    Schema::dropIfExists('cf_btm_holds');
});

describe('CalculatedFieldQueryModifier with BelongsToMany', function () {
    it('generates correct SQL for BelongsToMany aggregate subquery (not direct FK)', function () {
        $report = CustomReport::factory()->createSimple([
            'data_model' => CfBtmHold::class,
            'columns' => [
                [
                    'field' => 'status',
                    'type' => ColumnType::TEXT->value,
                    'label' => 'Status',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'processing_amount',
                    'type' => ColumnType::MONEY->value,
                    'label' => 'Total Transactions',
                    'relationship' => 'transactions',
                    'settings' => [],
                    'aggregate_function' => AggregateFunction::SUM->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'Double Amount',
                    'type' => ColumnType::MONEY->value,
                    'label' => 'Double Amount',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculated_expression' => [
                        'leftOperand' => 'transactions_sum_processing_amount',
                        'leftOperandType' => 'column',
                        'operation' => '*',
                        'rightOperand' => '2',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $modifier = new CalculatedFieldQueryModifier;
        $query = CfBtmHold::query();
        $modifier->apply($query, $report);

        $sql = $query->toRawSql();

        // Must NOT contain direct FK reference like transactions.hold_id
        expect($sql)->not->toContain('cf_btm_transactions"."hold_id"');

        // Must contain the pivot table join
        expect($sql)->toContain('cf_btm_hold_transaction');
    });

    it('does not throw SQL error when executing query with BelongsToMany aggregate', function () {
        $report = CustomReport::factory()->createSimple([
            'data_model' => CfBtmHold::class,
            'columns' => [
                [
                    'field' => 'status',
                    'type' => ColumnType::TEXT->value,
                    'label' => 'Status',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'processing_amount',
                    'type' => ColumnType::MONEY->value,
                    'label' => 'Total Transactions',
                    'relationship' => 'transactions',
                    'settings' => [],
                    'aggregate_function' => AggregateFunction::SUM->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'Double Amount',
                    'type' => ColumnType::MONEY->value,
                    'label' => 'Double Amount',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculated_expression' => [
                        'leftOperand' => 'transactions_sum_processing_amount',
                        'leftOperandType' => 'column',
                        'operation' => '*',
                        'rightOperand' => '2',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $modifier = new CalculatedFieldQueryModifier;
        $query = CfBtmHold::query();
        $modifier->apply($query, $report);

        // Should not throw QueryException about unknown column
        $results = $query->get();

        expect($results)->toHaveCount(2);

        // Verify BelongsToMany aggregate values: hold 1 has transactions 50+75=125, hold 2 has 30
        $hold1 = $results->firstWhere('status', 'active');
        $hold2 = $results->firstWhere('status', 'released');

        expect($hold1)->not->toBeNull();
        expect($hold2)->not->toBeNull();
        expect((float) $hold1->transactions_sum_processing_amount)->toBe(125.0);
        expect((float) $hold2->transactions_sum_processing_amount)->toBe(30.0);
    });
});

describe('CalculatedFieldQueryModifier over a pivot that declares a related column', function () {
    it('reads the related column for an aggregate operand', function () {
        DB::table('cf_btm_hold_transaction')->update(['processing_amount' => 1]);

        $report = CustomReport::factory()->createSimple([
            'data_model' => CfBtmHold::class,
            'columns' => [
                [
                    'field' => 'status',
                    'type' => ColumnType::TEXT->value,
                    'label' => 'Status',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'processing_amount',
                    'type' => ColumnType::MONEY->value,
                    'label' => 'Total Transactions',
                    'relationship' => 'transactions',
                    'settings' => [],
                    'aggregate_function' => AggregateFunction::SUM->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'Double Amount',
                    'type' => ColumnType::MONEY->value,
                    'label' => 'Double Amount',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculated_expression' => [
                        'leftOperand' => 'transactions_sum_processing_amount',
                        'leftOperandType' => 'column',
                        'operation' => '*',
                        'rightOperand' => '2',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $query = CfBtmHold::query();
        (new CalculatedFieldQueryModifier)->apply($query, $report);
        $hold = $query->get()->firstWhere('status', 'active');

        expect((float) $hold->transactions_sum_processing_amount)->toBe(125.0)
            ->and((float) $hold->calculated_double_amount)->toBe(250.0);
    });
});

describe('CalculatedFieldQueryModifier COUNT_DISTINCT', function () {
    it('generates COUNT(DISTINCT ...) syntax instead of COUNT_DISTINCT(...)', function () {
        $report = CustomReport::factory()->createSimple([
            'data_model' => CfBtmHold::class,
            'columns' => [
                [
                    'field' => 'status',
                    'type' => ColumnType::TEXT->value,
                    'label' => 'Status',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'type',
                    'type' => ColumnType::TEXT->value,
                    'label' => 'Distinct Types',
                    'relationship' => 'transactions',
                    'settings' => [],
                    'aggregate_function' => AggregateFunction::COUNT_DISTINCT->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'Doubled Distinct',
                    'type' => ColumnType::NUMBER->value,
                    'label' => 'Doubled Distinct',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculated_expression' => [
                        'leftOperand' => 'transactions_count_distinct_type',
                        'leftOperandType' => 'column',
                        'operation' => '*',
                        'rightOperand' => '2',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $modifier = new CalculatedFieldQueryModifier;
        $query = CfBtmHold::query();
        $modifier->apply($query, $report);

        $sql = $query->toRawSql();

        expect($sql)->not->toContain('COUNT_DISTINCT(')
            ->and(strtolower($sql))->toContain('count(distinct');
    });

    it('executes COUNT_DISTINCT query without SQL error', function () {
        $report = CustomReport::factory()->createSimple([
            'data_model' => CfBtmHold::class,
            'columns' => [
                [
                    'field' => 'status',
                    'type' => ColumnType::TEXT->value,
                    'label' => 'Status',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::SIMPLE->value,
                ],
                [
                    'field' => 'type',
                    'type' => ColumnType::TEXT->value,
                    'label' => 'Distinct Types',
                    'relationship' => 'transactions',
                    'settings' => [],
                    'aggregate_function' => AggregateFunction::COUNT_DISTINCT->value,
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'Doubled Distinct',
                    'type' => ColumnType::NUMBER->value,
                    'label' => 'Doubled Distinct',
                    'relationship' => null,
                    'settings' => [],
                    'aggregate_function' => null,
                    'classification' => ColumnClassification::CALCULATED->value,
                    'calculated_expression' => [
                        'leftOperand' => 'transactions_count_distinct_type',
                        'leftOperandType' => 'column',
                        'operation' => '*',
                        'rightOperand' => '2',
                        'rightOperandType' => 'constant',
                    ],
                ],
            ],
        ]);

        $modifier = new CalculatedFieldQueryModifier;
        $query = CfBtmHold::query();
        $modifier->apply($query, $report);

        expect(fn () => $query->get())->not->toThrow(QueryException::class);
    });
});
