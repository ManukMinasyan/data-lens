<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('Calculated Date Field Tests', function () {
    beforeEach(function () {
        $this->tenant = Tenant::factory()->create(['name' => 'Date Test Tenant']);
        Context::add('tenant_id', $this->tenant->id);
        config()->set('data-lens.tenant_aware', true);

        $this->user = User::factory()->create(['name' => 'Date User']);

        $this->shippedAt = Carbon::create(2025, 3, 1, 10, 0, 0);
        $this->deliveredAt = Carbon::create(2025, 3, 15, 14, 0, 0);

        $this->order = Order::factory()->create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'total' => 100.00,
            'status' => 'completed',
            'shipped_at' => $this->shippedAt,
            'delivered_at' => $this->deliveredAt,
        ]);
    });

    afterEach(function () {
        Context::forget('tenant_id');
    });

    describe('DATE_ADD with real database records', function () {
        test('adds days to a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'estimated_arrival',
                    label: 'Estimated Arrival',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'shipped_at',
                        operation: CalculatedFieldOperation::DATE_ADD,
                        rightOperand: '7',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Shipped At',
                        rightOperandLabel: '7',
                        dateUnit: 'days'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_estimated_arrival);
            expect($result->toDateString())->toBe('2025-03-08');
        });

        test('adds weeks to a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'review_deadline',
                    label: 'Review Deadline',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'shipped_at',
                        operation: CalculatedFieldOperation::DATE_ADD,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Shipped At',
                        rightOperandLabel: '2',
                        dateUnit: 'weeks'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_review_deadline);
            expect($result->toDateString())->toBe('2025-03-15');
        });

        test('adds months to a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'warranty_expiry',
                    label: 'Warranty Expiry',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'shipped_at',
                        operation: CalculatedFieldOperation::DATE_ADD,
                        rightOperand: '3',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Shipped At',
                        rightOperandLabel: '3',
                        dateUnit: 'months'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_warranty_expiry);
            expect($result->toDateString())->toBe('2025-06-01');
        });

        test('adds years to a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'retention_end',
                    label: 'Retention End',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'shipped_at',
                        operation: CalculatedFieldOperation::DATE_ADD,
                        rightOperand: '1',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Shipped At',
                        rightOperandLabel: '1',
                        dateUnit: 'years'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_retention_end);
            expect($result->toDateString())->toBe('2026-03-01');
        });
    });

    describe('DATE_SUBTRACT with real database records', function () {
        test('subtracts days from a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'cutoff_date',
                    label: 'Cutoff Date',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_SUBTRACT,
                        rightOperand: '5',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: '5',
                        dateUnit: 'days'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_cutoff_date);
            expect($result->toDateString())->toBe('2025-03-10');
        });

        test('subtracts weeks from a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'prep_start',
                    label: 'Prep Start',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_SUBTRACT,
                        rightOperand: '1',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: '1',
                        dateUnit: 'weeks'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_prep_start);
            expect($result->toDateString())->toBe('2025-03-08');
        });

        test('subtracts months from a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'billing_start',
                    label: 'Billing Start',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_SUBTRACT,
                        rightOperand: '2',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: '2',
                        dateUnit: 'months'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_billing_start);
            expect($result->toDateString())->toBe('2025-01-15');
        });

        test('subtracts years from a date column', function () {
            $columns = [
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'historical_ref',
                    label: 'Historical Reference',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_SUBTRACT,
                        rightOperand: '1',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: '1',
                        dateUnit: 'years'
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

            expect($results)->toHaveCount(1);
            $result = Carbon::parse($results[0]->calculated_historical_ref);
            expect($result->toDateString())->toBe('2024-03-15');
        });
    });

    describe('DATE_DIFF with real database records', function () {
        test('calculates difference in days between two date columns', function () {
            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'transit_days',
                    label: 'Transit Days',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_DIFF,
                        rightOperand: 'shipped_at',
                        leftOperandType: 'column',
                        rightOperandType: 'column',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: 'Shipped At',
                        dateUnit: 'days'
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

            expect($results)->toHaveCount(1);
            expect((int) $results[0]->calculated_transit_days)->toBe(14);
        });

        test('calculates difference in weeks between two date columns', function () {
            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'transit_weeks',
                    label: 'Transit Weeks',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_DIFF,
                        rightOperand: 'shipped_at',
                        leftOperandType: 'column',
                        rightOperandType: 'column',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: 'Shipped At',
                        dateUnit: 'weeks'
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

            expect($results)->toHaveCount(1);
            expect((int) $results[0]->calculated_transit_weeks)->toBe(2);
        });

        test('calculates difference in months between two date columns', function () {
            $shippedAt = Carbon::create(2025, 1, 10);
            $deliveredAt = Carbon::create(2025, 4, 10);

            $order = Order::factory()->create([
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user->id,
                'total' => 200.00,
                'status' => 'completed',
                'shipped_at' => $shippedAt,
                'delivered_at' => $deliveredAt,
            ]);

            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'duration_months',
                    label: 'Duration Months',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_DIFF,
                        rightOperand: 'shipped_at',
                        leftOperandType: 'column',
                        rightOperandType: 'column',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: 'Shipped At',
                        dateUnit: 'months'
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

            $record = $results->firstWhere('id', $order->id);
            expect($record)->not->toBeNull();
            expect((int) $record->calculated_duration_months)->toBe(3);
        });

        test('calculates difference in years between two date columns', function () {
            $shippedAt = Carbon::create(2023, 6, 15);
            $deliveredAt = Carbon::create(2025, 6, 15);

            $order = Order::factory()->create([
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user->id,
                'total' => 300.00,
                'status' => 'completed',
                'shipped_at' => $shippedAt,
                'delivered_at' => $deliveredAt,
            ]);

            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'duration_years',
                    label: 'Duration Years',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_DIFF,
                        rightOperand: 'shipped_at',
                        leftOperandType: 'column',
                        rightOperandType: 'column',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: 'Shipped At',
                        dateUnit: 'years'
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

            $record = $results->firstWhere('id', $order->id);
            expect($record)->not->toBeNull();
            expect((int) $record->calculated_duration_years)->toBe(2);
        });
    });

    describe('SQL generation for date operations', function () {
        test('generates DATE_ADD SQL with column mappings', function (string $unit, string $sqlUnit) {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'shipped_at',
                operation: CalculatedFieldOperation::DATE_ADD,
                rightOperand: '10',
                leftOperandType: 'column',
                rightOperandType: 'constant',
                dateUnit: $unit
            );

            $columnMappings = ['shipped_at' => 'orders.shipped_at'];
            $sql = $expression->toSqlExpression($columnMappings);

            expect($sql)->toBe("DATE_ADD(orders.shipped_at, INTERVAL 10 {$sqlUnit})");
        })->with([
            'days' => ['days', 'DAY'],
            'weeks' => ['weeks', 'WEEK'],
            'months' => ['months', 'MONTH'],
            'quarters' => ['quarters', 'QUARTER'],
            'years' => ['years', 'YEAR'],
        ]);

        test('generates DATE_SUB SQL with column mappings', function (string $unit, string $sqlUnit) {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'delivered_at',
                operation: CalculatedFieldOperation::DATE_SUBTRACT,
                rightOperand: '5',
                leftOperandType: 'column',
                rightOperandType: 'constant',
                dateUnit: $unit
            );

            $columnMappings = ['delivered_at' => 'orders.delivered_at'];
            $sql = $expression->toSqlExpression($columnMappings);

            expect($sql)->toBe("DATE_SUB(orders.delivered_at, INTERVAL 5 {$sqlUnit})");
        })->with([
            'days' => ['days', 'DAY'],
            'weeks' => ['weeks', 'WEEK'],
            'months' => ['months', 'MONTH'],
            'quarters' => ['quarters', 'QUARTER'],
            'years' => ['years', 'YEAR'],
        ]);

        test('generates TIMESTAMPDIFF SQL with column mappings', function (string $unit, string $sqlUnit) {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'delivered_at',
                operation: CalculatedFieldOperation::DATE_DIFF,
                rightOperand: 'shipped_at',
                leftOperandType: 'column',
                rightOperandType: 'column',
                dateUnit: $unit
            );

            $columnMappings = [
                'delivered_at' => 'orders.delivered_at',
                'shipped_at' => 'orders.shipped_at',
            ];
            $sql = $expression->toSqlExpression($columnMappings);

            expect($sql)->toBe("TIMESTAMPDIFF({$sqlUnit}, orders.shipped_at, orders.delivered_at)");
        })->with([
            'days' => ['days', 'DAY'],
            'weeks' => ['weeks', 'WEEK'],
            'months' => ['months', 'MONTH'],
            'quarters' => ['quarters', 'QUARTER'],
            'years' => ['years', 'YEAR'],
        ]);

        test('generates correct SQL in full query context', function () {
            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'eta',
                    label: 'ETA',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'shipped_at',
                        operation: CalculatedFieldOperation::DATE_ADD,
                        rightOperand: '14',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        dateUnit: 'days'
                    )
                ),
            ];

            $report = CustomReport::factory()->create([
                'tenant_id' => $this->tenant->id,
                'data_model' => Order::class,
                'columns' => $columns,
            ]);

            $query = $report->data_model::query();
            $modifier = new CalculatedFieldQueryModifier;
            $query = $modifier->apply($query, $report);
            $sql = $query->toSql();

            expect($sql)->toContain('DATE_ADD(`shipped_at`, INTERVAL 14 DAY)');
            expect($sql)->toContain('as calculated_eta');
        });
    });

    describe('Human readable output for date operations', function () {
        test('formats DATE_ADD as "column + N unit"', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'shipped_at',
                operation: CalculatedFieldOperation::DATE_ADD,
                rightOperand: '30',
                leftOperandType: 'column',
                rightOperandType: 'constant',
                leftOperandLabel: 'Shipped At',
                rightOperandLabel: '30',
                dateUnit: 'days'
            );

            expect($expression->toHumanReadable())->toBe('Shipped At + 30 days');
        });

        test('formats DATE_SUBTRACT as "column - N unit"', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'delivered_at',
                operation: CalculatedFieldOperation::DATE_SUBTRACT,
                rightOperand: '2',
                leftOperandType: 'column',
                rightOperandType: 'constant',
                leftOperandLabel: 'Delivered At',
                rightOperandLabel: '2',
                dateUnit: 'months'
            );

            expect($expression->toHumanReadable())->toBe('Delivered At - 2 months');
        });

        test('formats DATE_DIFF as "column1 ↔ column2 (unit)"', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'delivered_at',
                operation: CalculatedFieldOperation::DATE_DIFF,
                rightOperand: 'shipped_at',
                leftOperandType: 'column',
                rightOperandType: 'column',
                leftOperandLabel: 'Delivered At',
                rightOperandLabel: 'Shipped At',
                dateUnit: 'weeks'
            );

            expect($expression->toHumanReadable())->toBe('Delivered At ↔ Shipped At (weeks)');
        });

        test('uses operand values when labels are not set', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'shipped_at',
                operation: CalculatedFieldOperation::DATE_ADD,
                rightOperand: '7',
                leftOperandType: 'column',
                rightOperandType: 'constant',
                dateUnit: 'days'
            );

            expect($expression->toHumanReadable())->toBe('shipped_at + 7 days');
        });
    });

    describe('NULL handling for date operations', function () {
        test('null shipped_at produces null result for DATE_ADD', function () {
            Order::factory()->create([
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user->id,
                'total' => 50.00,
                'status' => 'pending',
                'shipped_at' => null,
                'delivered_at' => null,
            ]);

            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'eta',
                    label: 'ETA',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'shipped_at',
                        operation: CalculatedFieldOperation::DATE_ADD,
                        rightOperand: '7',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Shipped At',
                        rightOperandLabel: '7',
                        dateUnit: 'days'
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

            $nullOrder = $results->firstWhere('shipped_at', null);
            expect($nullOrder)->not->toBeNull();
            expect($nullOrder->calculated_eta)->toBeNull();
        });

        test('null date column produces null result for DATE_SUBTRACT', function () {
            Order::factory()->create([
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user->id,
                'total' => 50.00,
                'status' => 'pending',
                'shipped_at' => null,
                'delivered_at' => null,
            ]);

            $columns = [
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'pre_delivery',
                    label: 'Pre Delivery',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_SUBTRACT,
                        rightOperand: '3',
                        leftOperandType: 'column',
                        rightOperandType: 'constant',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: '3',
                        dateUnit: 'days'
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

            $nullOrder = $results->firstWhere('delivered_at', null);
            expect($nullOrder)->not->toBeNull();
            expect($nullOrder->calculated_pre_delivery)->toBeNull();
        });

        test('null date columns produce null result for DATE_DIFF', function () {
            Order::factory()->create([
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user->id,
                'total' => 50.00,
                'status' => 'pending',
                'shipped_at' => null,
                'delivered_at' => null,
            ]);

            $columns = [
                new ColumnData(
                    field: 'shipped_at',
                    label: 'Shipped At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'delivered_at',
                    label: 'Delivered At',
                    type: ColumnType::DATE,
                    classification: ColumnClassification::SIMPLE
                ),
                new ColumnData(
                    field: 'transit_days',
                    label: 'Transit Days',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::CALCULATED,
                    calculatedExpression: new CalculatedFieldExpression(
                        leftOperand: 'delivered_at',
                        operation: CalculatedFieldOperation::DATE_DIFF,
                        rightOperand: 'shipped_at',
                        leftOperandType: 'column',
                        rightOperandType: 'column',
                        leftOperandLabel: 'Delivered At',
                        rightOperandLabel: 'Shipped At',
                        dateUnit: 'days'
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

            $nullOrder = $results->firstWhere('shipped_at', null);
            expect($nullOrder)->not->toBeNull();
            expect($nullOrder->calculated_transit_days)->toBeNull();
        });
    });

    describe('Serialization round-trip', function () {
        test('dateUnit survives toArray and from cycle', function () {
            $original = new CalculatedFieldExpression(
                leftOperand: 'shipped_at',
                operation: CalculatedFieldOperation::DATE_ADD,
                rightOperand: '14',
                leftOperandType: 'column',
                rightOperandType: 'constant',
                leftOperandLabel: 'Shipped At',
                rightOperandLabel: '14',
                dateUnit: 'weeks'
            );

            $array = $original->toArray();
            $restored = CalculatedFieldExpression::from($array);

            expect($restored->dateUnit)->toBe('weeks');
            expect($restored->operation)->toBe(CalculatedFieldOperation::DATE_ADD);
            expect($restored->leftOperand)->toBe('shipped_at');
            expect($restored->rightOperand)->toBe('14');
            expect($restored->leftOperandType)->toBe('column');
            expect($restored->rightOperandType)->toBe('constant');
        });

        test('dateUnit round-trips for all date operations', function (CalculatedFieldOperation $operation, string $rightType) {
            $original = new CalculatedFieldExpression(
                leftOperand: 'start_date',
                operation: $operation,
                rightOperand: $rightType === 'constant' ? '5' : 'end_date',
                leftOperandType: 'column',
                rightOperandType: $rightType,
                dateUnit: 'months'
            );

            $array = $original->toArray();
            $restored = CalculatedFieldExpression::from($array);

            expect($restored->dateUnit)->toBe('months');
            expect($restored->operation)->toBe($operation);
        })->with([
            'DATE_ADD' => [CalculatedFieldOperation::DATE_ADD, 'constant'],
            'DATE_SUBTRACT' => [CalculatedFieldOperation::DATE_SUBTRACT, 'constant'],
            'DATE_DIFF' => [CalculatedFieldOperation::DATE_DIFF, 'column'],
        ]);
    });

    describe('Backward compatibility', function () {
        test('existing expressions without dateUnit deserialize with null default', function () {
            $data = [
                'leftOperand' => 'price',
                'operation' => '+',
                'rightOperand' => 'tax',
                'leftOperandType' => 'column',
                'rightOperandType' => 'column',
            ];

            $expression = CalculatedFieldExpression::from($data);

            expect($expression->dateUnit)->toBeNull();
            expect($expression->operation)->toBe(CalculatedFieldOperation::ADD);
            expect($expression->toSqlExpression())->toBe('(`price`) + (`tax`)');
        });

        test('arithmetic expressions still work after date operation additions', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: 'total',
                operation: CalculatedFieldOperation::MULTIPLY,
                rightOperand: '1.1',
                leftOperandType: 'column',
                rightOperandType: 'constant'
            );

            expect($expression->dateUnit)->toBeNull();
            expect($expression->toSqlExpression())->toBe('(`total`) * (1.1)');
            expect($expression->toHumanReadable())->toBe('total * 1.1');
        });

        test('old serialized data without dateUnit key deserializes correctly', function () {
            $data = [
                'leftOperand' => 'quantity',
                'operation' => '*',
                'rightOperand' => 'price',
                'leftOperandType' => 'column',
                'rightOperandType' => 'column',
                'leftOperandLabel' => 'Quantity',
                'rightOperandLabel' => 'Price',
            ];

            $expression = CalculatedFieldExpression::from($data);

            expect($expression->dateUnit)->toBeNull();
            expect($expression->operation)->toBe(CalculatedFieldOperation::MULTIPLY);
            expect($expression->toHumanReadable())->toBe('Quantity * Price');

            $roundTripped = CalculatedFieldExpression::from($expression->toArray());
            expect($roundTripped->dateUnit)->toBeNull();
            expect($roundTripped->operation)->toBe(CalculatedFieldOperation::MULTIPLY);
        });
    });
});
