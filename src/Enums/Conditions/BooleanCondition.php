<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums\Conditions;

enum BooleanCondition: string
{
    case IS_TRUE = 'is_true';
    case IS_FALSE = 'is_false';
    case IS_NULL = 'is_null';
    case IS_NOT_NULL = 'is_not_null';
}
