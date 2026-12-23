<?php

declare(strict_types=1);

use Padmission\DataLens\Columns\Form\CalculatedFieldConfigAction;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumnConfiguration;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;

/**
 * Pins the contract that the dropdown key produced by
 * CalculatedFieldConfigAction::buildColumnKey() (the value stored as a
 * calculated-field operand) MUST equal the column alias that
 * CalculatedFieldQueryModifier::buildAggregateColumnName() emits in SQL.
 *
 * When they diverge the SELECT aliases the aggregate one way and the
 * CASE WHEN expression references it the other way — MySQL throws
 * "Unknown column" at runtime.
 */
describe('CalculatedFieldConfigAction column key vs. SQL aggregate alias', function () {
    foreach (array_keys(AggregateColumnConfiguration::COLUMN_NAME_FORMATS) as $functionValue) {
        test("dropdown key matches SQL alias for {$functionValue}", function () use ($functionValue) {
            $relationship = 'current_tenancies';
            $field = 'id';

            $action = new CalculatedFieldConfigAction;
            $dropdownKey = invade($action)->buildColumnKey([
                'field' => $field,
                'label' => 'Total',
                'relationship' => $relationship,
                'classification' => ColumnClassification::AGGREGATE->value,
                'aggregate_function' => AggregateFunction::from($functionValue),
            ]);

            $modifier = new CalculatedFieldQueryModifier;
            $columnData = new ColumnData(
                field: $field,
                label: 'Total',
                type: ColumnType::NUMBER,
                aggregateFunction: AggregateFunction::from($functionValue),
                relationship: $relationship,
                classification: ColumnClassification::AGGREGATE,
            );
            $sqlAlias = invade($modifier)->buildAggregateColumnName($columnData);

            expect($dropdownKey)->toBe($sqlAlias);
        });
    }
});
