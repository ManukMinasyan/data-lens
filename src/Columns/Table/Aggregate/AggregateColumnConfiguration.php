<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table\Aggregate;

use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;

/**
 * Configuration settings for aggregate columns
 */
class AggregateColumnConfiguration
{
    /**
     * Default page size for preloading data
     */
    public const int DEFAULT_BATCH_SIZE = 25;

    /**
     * Default cache duration in seconds
     */
    public const int DEFAULT_CACHE_TTL = 300;

    /**
     * Custom fields table name
     */
    public const string CUSTOM_FIELDS_TABLE = 'custom_field_values';

    /**
     * Custom field values column prefix
     */
    public const string CUSTOM_FIELD_PREFIX = 'custom_fields::';

    /**
     * Column name formatting patterns by aggregate function
     */
    public const array COLUMN_NAME_FORMATS = [
        AggregateFunction::COUNT->value => '{relationship}_count',
        AggregateFunction::COUNT_DISTINCT->value => '{relationship}_distinct_count_{field}',
        AggregateFunction::SUM->value => '{relationship}_sum_{field}',
        AggregateFunction::AVG->value => '{relationship}_avg_{field}',
        AggregateFunction::MIN->value => '{relationship}_min_{field}',
        AggregateFunction::MAX->value => '{relationship}_max_{field}',
        AggregateFunction::CONCATENATE->value => '{relationship}_concat_values_{field}',
    ];

    /**
     * Default number formatting options
     */
    public const array DEFAULT_NUMBER_FORMAT = [
        'decimalPlaces' => 2,
        'decimalSeparator' => '.',
        'thousandsSeparator' => ',',
    ];

    /**
     * Mapping of column types to formatting
     */
    public const array TYPE_FORMATTING_MAP = [
        ColumnType::MONEY->value => 'money',
        ColumnType::NUMBER->value => 'numeric',
        ColumnType::DATE->value => 'date',
        ColumnType::DATE_TIME->value => 'dateTime',
    ];
}
