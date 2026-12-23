<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums\Conditions;

enum SelectCondition: string
{
    case IN = 'in';
    case NOT_IN = 'not_in';
    case IS_NULL = 'is_null';
    case IS_NOT_NULL = 'is_not_null';
}
