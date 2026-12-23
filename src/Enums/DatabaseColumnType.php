<?php

namespace Padmission\DataLens\Enums;

enum DatabaseColumnType: string
{
    case STRING = 'string';
    case TEXT = 'text';
    case INTEGER = 'integer';
    case FLOAT = 'float';
    case DECIMAL = 'decimal';
    case BOOLEAN = 'boolean';
    case DATE = 'date';
    case DATETIME = 'datetime';
    case TIMESTAMP = 'timestamp';
    case TIME = 'time';
    case JSON = 'json';
    case JSONB = 'jsonb';
    case UUID = 'uuid';
    case ENUM = 'enum';

    public static function fromType(string $type): self
    {
        return match (strtolower($type)) {
            'text', 'longtext', 'mediumtext', 'tinytext' => self::TEXT,
            'integer', 'int', 'int4', 'bigint', 'int8', 'smallint', 'int2', 'mediumint' => self::INTEGER,
            'float', 'double', 'real' => self::FLOAT,
            'decimal', 'numeric', 'money' => self::DECIMAL,
            'boolean', 'bool', 'bit', 'tinyint' => self::BOOLEAN,
            'date' => self::DATE,
            'datetime', 'datetime2', 'datetimetz' => self::DATETIME,
            'timestamp', 'timestamptz' => self::TIMESTAMP,
            'time', 'timetz' => self::TIME,
            'json', 'json_array' => self::JSON,
            'jsonb' => self::JSONB,
            'uuid', 'guid', 'uniqueidentifier' => self::UUID,
            'enum' => self::ENUM,
            default => self::STRING,
        };
    }

    public function toFilterType(): FilterType
    {
        return match ($this) {
            self::STRING, self::TEXT, self::UUID, self::ENUM, self::TIME, self::JSON, self::JSONB => FilterType::TEXT,
            self::INTEGER, self::FLOAT, self::DECIMAL => FilterType::NUMBER,
            self::DATE, self::DATETIME, self::TIMESTAMP => FilterType::DATE,
            self::BOOLEAN => FilterType::BOOLEAN,
        };
    }

    public function toColumnType(): ColumnType
    {
        return match ($this) {
            self::STRING, self::TEXT, self::UUID, self::ENUM, self::TIME, self::JSON, self::JSONB => ColumnType::TEXT,
            self::INTEGER, self::FLOAT, self::DECIMAL => ColumnType::NUMBER,
            self::DATE => ColumnType::DATE,
            self::DATETIME, self::TIMESTAMP => ColumnType::DATE_TIME,
            self::BOOLEAN => ColumnType::BOOLEAN,
            default => ColumnType::TEXT,
        };
    }
}
