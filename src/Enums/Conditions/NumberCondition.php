<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums\Conditions;

enum NumberCondition: string
{
    case EQUALS = 'equals';
    case NOT_EQUALS = 'not_equals';
    case GREATER_THAN = 'greater_than';
    case GREATER_THAN_OR_EQUAL = 'greater_than_or_equal';
    case LESS_THAN = 'less_than';
    case LESS_THAN_OR_EQUAL = 'less_than_or_equal';
    case BETWEEN = 'between';
    case NOT_BETWEEN = 'not_between';
    case IS_NULL = 'is_null';
    case IS_NOT_NULL = 'is_not_null';
}
