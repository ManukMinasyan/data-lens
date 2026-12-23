<?php

declare(strict_types=1);

namespace Padmission\DataLens\Exceptions;

use Exception;

class CalculatedColumnException extends Exception
{
    public static function missingExpression(string $field): self
    {
        return new self(__('data-lens::data-lens.exceptions.calculated_column.missing_expression', ['field' => $field]));
    }

    public static function invalidOperand(string $operand): self
    {
        return new self(__('data-lens::data-lens.exceptions.calculated_column.invalid_operand', ['operand' => $operand]));
    }

    public static function divisionByZero(): self
    {
        return new self(__('data-lens::data-lens.exceptions.calculated_column.division_by_zero'));
    }

    public static function unsupportedOperation(string $operation): self
    {
        return new self(__('data-lens::data-lens.exceptions.calculated_column.unsupported_operation', ['operation' => $operation]));
    }
}
