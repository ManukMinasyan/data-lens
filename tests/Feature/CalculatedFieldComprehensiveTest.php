<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\OrderItem;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('Calculated Field Comprehensive Tests', function () {
    // Helper function to get calculated field value
    $getCalcValue = function ($result, $fieldName) {
        $calcFieldName = 'calculated_' . $fieldName;

        return isset($result->{$calcFieldName}) ? (float) $result->{$calcFieldName} : null;
    };

    beforeEach(function () {
        // Create a test tenant and set context
        $this->tenant = Tenant::factory()->create(['name' => 'Test Tenant']);
        Context::add('tenant_id', $this->tenant->id);

        // Create test orders with known values
        $this->user1 = User::factory()->create(['name' => 'User 1']);
        $this->user2 = User::factory()->create(['name' => 'User 2']);

        $this->order1 = Order::factory()->create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user1->id,
            'total' => 100.00,
            'status' => 'completed',
        ]);

        $this->order2 = Order::factory()->create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user1->id,
            'total' => 200.00,
            'status' => 'processing',
        ]);

        $this->order3 = Order::factory()->create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user2->id,
            'total' => 50.00,
            'status' => 'completed',
        ]);

        // Create order items for aggregate tests
        OrderItem::factory()->create([
            'order_id' => $this->order1->id,
            'name' => 'Item 1',
            'quantity' => 2,
            'price' => 25.00,
        ]);

        OrderItem::factory()->create([
            'order_id' => $this->order1->id,
            'name' => 'Item 2',
            'quantity' => 1,
            'price' => 50.00,
        ]);

        OrderItem::factory()->create([
            'order_id' => $this->order2->id,
            'name' => 'Item 3',
            'quantity' => 4,
            'price' => 50.00,
        ]);
    });

    afterEach(function () {
        Context::forget('tenant_id');
    });

    describe('Simple Column + Constant Calculations', function () {
        test('adds constant to simple column', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'total_plus_10',
                    label: 'Total + 10',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::ADD,
                        rightOperand: '10',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);

            // The calculated fields should be properly computed
            // Since we created orders with totals of 100, 200, and 50
            $calculatedValues = $results->pluck('calculated_total_plus_10')->map(fn ($v) => (float) $v)->sort()->values();
            expect($calculatedValues[0])->toBe(60.00);   // 50 + 10
            expect($calculatedValues[1])->toBe(110.00);  // 100 + 10
            expect($calculatedValues[2])->toBe(210.00);  // 200 + 10
        });

        test('subtracts constant from simple column', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'total_minus_20',
                    label: 'Total - 20',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::SUBTRACT,
                        rightOperand: '20',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            expect((float) $results[0]->calculated_total_minus_20)->toBe(80.0);
            expect((float) $results[1]->calculated_total_minus_20)->toBe(180.0);
            expect((float) $results[2]->calculated_total_minus_20)->toBe(30.0);
        });

        test('multiplies simple column by constant', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'total_times_1_1',
                    label: 'Total * 1.1 (10% markup)',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '1.1',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            expect(round((float) $results[0]->calculated_total_times_1_1, 2))->toBe(110.00);
            expect(round((float) $results[1]->calculated_total_times_1_1, 2))->toBe(220.00);
            expect(round((float) $results[2]->calculated_total_times_1_1, 2))->toBe(55.00);
        });

        test('divides simple column by constant', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'half_total',
                    label: 'Half Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::DIVIDE,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            expect((float) $results[0]->calculated_half_total)->toBe(50.00);
            expect((float) $results[1]->calculated_half_total)->toBe(100.00);
            expect((float) $results[2]->calculated_half_total)->toBe(25.00);
        });

        test('handles modulo operation', function () {
            $columns = [
                new ColumnData(
                    field: 'id',
                    label: 'ID',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'id_mod_3',
                    label: 'ID mod 3',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'id',
                        operation: CalculatedFieldOperation::MODULO,
                        rightOperand: '3',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            // Results will depend on auto-incremented IDs
            expect($results[0]->calculated_id_mod_3)->toBeGreaterThanOrEqual(0);
            expect($results[0]->calculated_id_mod_3)->toBeLessThan(3);
        });
    });

    describe('Simple Column + Simple Column Calculations', function () {
        test('calculates column differences', function () {
            // Add orders with different values
            Order::factory()->create([
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user1->id,
                'total' => 150.00,
                'id' => 1000,  // Force a known ID
            ]);

            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'id',
                    label: 'ID',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'diff',
                    label: 'Total - ID',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::SUBTRACT,
                        rightOperand: 'id',
                        leftOperandType: 'column',
                        rightOperandType: 'column'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            $record = $results->firstWhere('id', 1000);
            expect($record)->not->toBeNull();
            expect((float) $record->calculated_diff)->toBe(150.00 - 1000);  // -850
        });

        test('multiplies two columns', function () {
            $columns = [
                new ColumnData(
                    field: 'quantity',
                    label: 'Quantity',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'price',
                    label: 'Price',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'line_total',
                    label: 'Line Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'quantity',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: 'price',
                        leftOperandType: 'column',
                        rightOperandType: 'column'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => OrderItem::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            // Item 1: 2 * 25 = 50
            expect((float) $results[0]->calculated_line_total)->toBe(50.00);
            // Item 2: 1 * 50 = 50
            expect((float) $results[1]->calculated_line_total)->toBe(50.00);
            // Item 3: 4 * 50 = 200
            expect((float) $results[2]->calculated_line_total)->toBe(200.00);
        });
    });

    describe('Aggregate Column Calculations', function () {
        test('calculates sum of aggregate column plus constant', function () {
            $columns = [
                new ColumnData(
                    field: 'id',
                    label: 'User ID',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'total',
                    label: 'Total Orders',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::AGGREGATE,
                    aggregateFunction: AggregateFunction::SUM,
                    relationship: 'orders'
                ),
                new ColumnData(
                    field: 'total_with_fee',
                    label: 'Total + Processing Fee',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'orders_sum_total',
                        operation: CalculatedFieldOperation::ADD,
                        rightOperand: '25',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => User::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            // User 1 has orders totaling 300 (100 + 200)
            $user1Result = $results->firstWhere('id', $this->user1->id);
            expect((float) $user1Result->orders_sum_total)->toBe(300.00);
            expect((float) $user1Result->calculated_total_with_fee)->toBe(325.00);

            // User 2 has orders totaling 50
            $user2Result = $results->firstWhere('id', $this->user2->id);
            expect((float) $user2Result->orders_sum_total)->toBe(50.00);
            expect((float) $user2Result->calculated_total_with_fee)->toBe(75.00);
        });

        test('combines aggregate with simple column', function () {
            $columns = [
                new ColumnData(
                    field: 'name',
                    label: 'User Name',
                    type: ColumnType::TEXT,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'id',
                    label: 'Order Count',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::AGGREGATE,
                    aggregateFunction: AggregateFunction::COUNT,
                    relationship: 'orders'
                ),
                new ColumnData(
                    field: 'loyalty_score',
                    label: 'Loyalty Score',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'orders_count',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '10',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => User::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            $user1Result = $results->firstWhere('name', 'User 1');
            expect($user1Result->orders_count)->toBe(2);
            expect((float) $user1Result->calculated_loyalty_score)->toBe(20.0);

            $user2Result = $results->firstWhere('name', 'User 2');
            expect($user2Result->orders_count)->toBe(1);
            expect((float) $user2Result->calculated_loyalty_score)->toBe(10.0);
        });
    });

    describe('Division by Zero Handling', function () {
        test('returns null for division by zero with constant', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'invalid_calc',
                    label: 'Invalid Division',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::DIVIDE,
                        rightOperand: '0',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            expect($results[0]->calculated_invalid_calc)->toBeNull();
            expect($results[1]->calculated_invalid_calc)->toBeNull();
            expect($results[2]->calculated_invalid_calc)->toBeNull();
        });

        test('returns null for modulo by zero', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'invalid_mod',
                    label: 'Invalid Modulo',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::MODULO,
                        rightOperand: '0',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            expect($results[0]->calculated_invalid_mod)->toBeNull();
            expect($results[1]->calculated_invalid_mod)->toBeNull();
            expect($results[2]->calculated_invalid_mod)->toBeNull();
        });
    });

    describe('Calculated Column References', function () {
        test('uses calculated column in another calculation', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'id',
                    label: 'ID',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'adjusted_total',
                    label: 'Adjusted Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::ADD,
                        rightOperand: '10',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
                new ColumnData(
                    field: 'doubled_adjusted',
                    label: 'Doubled Adjusted',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'adjusted_total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $service = new ReportDataService;
            $results = $service->getRawData($report);

            expect($results)->toHaveCount(3);
            // Order 1: total = 100, adjusted = 110, doubled = 220
            expect((float) $results[0]->calculated_adjusted_total)->toBe(110.00);
            expect((float) $results[0]->calculated_doubled_adjusted)->toBe(220.00);
            // Order 2: total = 200, adjusted = 210, doubled = 420
            expect((float) $results[1]->calculated_adjusted_total)->toBe(210.00);
            expect((float) $results[1]->calculated_doubled_adjusted)->toBe(420.00);
        });
    });

    describe('SQL Generation Validation', function () {
        test('generates correct SQL for calculated fields', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'calc_field',
                    label: 'Calculated',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::MULTIPLY,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            // Build the query directly to inspect SQL
            $query = $report->data_model::query();
            $modifier = new CalculatedFieldQueryModifier;
            $query = $modifier->apply($query, $report);
            $sql = $query->toSql();

            expect($sql)->toContain('(`total`) * (2) as calculated_calc_field');
        });

        test('generates division protection in SQL', function () {
            $columns = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'id',
                    label: 'ID',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'ratio',
                    label: 'Ratio',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'total',
                        operation: CalculatedFieldOperation::DIVIDE,
                        rightOperand: 'id',
                        leftOperandType: 'column',
                        rightOperandType: 'column'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            // Build the query directly to inspect SQL
            $query = $report->data_model::query();
            $modifier = new CalculatedFieldQueryModifier;
            $query = $modifier->apply($query, $report);
            $sql = $query->toSql();

            expect($sql)->toContain('CASE WHEN');
            expect($sql)->toContain('THEN NULL ELSE');
            expect($sql)->toContain('(`total`) / (`id`)');
        });
    });
});
