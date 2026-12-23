<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums\Conditions;

enum DateCondition: string
{
    case EQUALS = 'equals';
    case NOT_EQUALS = 'not_equals';
    case BEFORE = 'before';
    case ON_OR_BEFORE = 'on_or_before';
    case AFTER = 'after';
    case ON_OR_AFTER = 'on_or_after';
    case BETWEEN = 'between';
    case NOT_BETWEEN = 'not_between';
    case TODAY = 'today';
    case YESTERDAY = 'yesterday';
    case THIS_WEEK = 'this_week';
    case LAST_WEEK = 'last_week';
    case THIS_MONTH = 'this_month';
    case LAST_MONTH = 'last_month';
    case THIS_YEAR = 'this_year';
    case LAST_YEAR = 'last_year';
    case IN_THE_LAST = 'in_the_last';
    case IN_THE_NEXT = 'in_the_next';
    case LAST_X_DAYS = 'last_x_days';
    case LAST_X_WEEKS = 'last_x_weeks';
    case LAST_X_MONTHS = 'last_x_months';
    case NEXT_X_DAYS = 'next_x_days';
    case NEXT_X_WEEKS = 'next_x_weeks';
    case NEXT_X_MONTHS = 'next_x_months';
    case IS_NULL = 'is_null';
    case IS_NOT_NULL = 'is_not_null';
}
