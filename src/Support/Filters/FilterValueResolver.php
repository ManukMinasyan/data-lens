<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support\Filters;

use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;

class FilterValueResolver
{
    public static function resolve(
        FieldExpressionContent $data,
        mixed $literalValue,
        ?string $modelClass = null,
        ?FilterType $expectedType = null,
    ): FilterValueOperand {
        return match ($data->valueSource) {
            'field' => self::resolveField($data),
            'dynamic' => self::resolveDynamic($data, $modelClass, $expectedType),
            default => FilterValueOperand::literal($literalValue),
        };
    }

    private static function resolveField(FieldExpressionContent $data): FilterValueOperand
    {
        $column = $data->valueField;

        if ($column === null || $column === '' || ! self::isValidColumn($column)) {
            return FilterValueOperand::unresolved();
        }

        return FilterValueOperand::column($column);
    }

    private static function resolveDynamic(
        FieldExpressionContent $data,
        ?string $modelClass,
        ?FilterType $expectedType,
    ): FilterValueOperand {
        if ($data->valueDynamic === null || $data->valueDynamic === '') {
            return FilterValueOperand::unresolved();
        }

        $definition = DataLens::getFilterValue($data->valueDynamic);
        if (! $definition instanceof DynamicValueDefinition) {
            return FilterValueOperand::unresolved();
        }

        if ($expectedType instanceof FilterType && $definition->getType() !== $expectedType) {
            return FilterValueOperand::unresolved();
        }

        if ($modelClass !== null && ! $definition->appliesToModel($modelClass)) {
            return FilterValueOperand::unresolved();
        }

        $value = $definition->resolve();
        if ($value === null || $value === '') {
            return FilterValueOperand::unresolved();
        }

        return FilterValueOperand::literal($value);
    }

    private static function isValidColumn(string $column): bool
    {
        return preg_match('/^[A-Za-z0-9_.]+$/', $column) === 1;
    }
}
