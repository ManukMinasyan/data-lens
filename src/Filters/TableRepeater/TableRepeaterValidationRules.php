<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Illuminate\Validation\Rule;
use Padmission\DataLens\Enums\LogicOperator;

class TableRepeaterValidationRules
{
    public static function modalFormRules(): array
    {
        return array_merge(
            self::getBaseValidationRules(),
            self::getFieldExpressionValidationRules(),
            self::getRelationshipExpressionValidationRules(),
            self::getAggregateExpressionValidationRules()
        );
    }

    private static function getBaseValidationRules(): array
    {
        return [
            'data.logic_operator' => [
                'required',
                'string',
                Rule::enum(LogicOperator::class),
            ],
            'data.expressions' => [
                'array',
            ],
            'data.expressions.*.type' => [
                'required',
                'string',
                'in:field_expression,relationship_expression,aggregate_expression',
            ],
            'data.expressions.*.data' => [
                'required',
                'array',
            ],
        ];
    }

    private static function getFieldExpressionValidationRules(): array
    {
        return [
            'data.expressions.*.data.field' => [
                'required_if:data.expressions.*.type,field_expression',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'data.expressions.*.data.operator' => [
                'required_if:data.expressions.*.type,field_expression',
                'string',
            ],
            'data.expressions.*.data.value' => [
                'nullable',
                'max:255',
            ],
            'data.expressions.*.data.value_start' => [
                'nullable',
                'max:255',
            ],
            'data.expressions.*.data.value_end' => [
                'nullable',
                'max:255',
            ],
        ];
    }

    private static function getRelationshipExpressionValidationRules(): array
    {
        return [
            'data.expressions.*.data.relationship' => [
                'required_if:data.expressions.*.type,relationship_expression',
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'data.expressions.*.data.parent_relationship' => [
                'required_if:data.expressions.*.type,relationship_expression',
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'data.expressions.*.data.type' => [
                'required_if:data.expressions.*.type,relationship_expression',
                'string',
                'in:has,doesnt_have',
            ],
            'data.expressions.*.data.fields' => [
                'nullable',
                'array',
            ],
            'data.expressions.*.data.fields.*.field' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'data.expressions.*.data.fields.*.operator' => [
                'required',
                'string',
            ],
            'data.expressions.*.data.fields.*.value' => [
                'nullable',
                'max:255',
            ],
        ];
    }

    private static function getAggregateExpressionValidationRules(): array
    {
        return [
            'data.expressions.*.data.aggregate_function' => [
                'required_if:data.expressions.*.type,aggregate_expression',
                'string',
                'in:COUNT,SUM,AVG,MIN,MAX',
            ],
            'data.expressions.*.data.aggregate_filters' => [
                'nullable',
                'array',
            ],
            'data.expressions.*.data.aggregate_filters_logic_operator' => [
                'nullable',
                'string',
                'in:and,or',
            ],
            'data.expressions.*.data.aggregate_filters.*.type' => [
                'nullable',
                'string',
            ],
            'data.expressions.*.data.aggregate_filters.*.data' => [
                'nullable',
                'array',
            ],
        ];
    }

    public static function validationMessages(): array
    {
        return [
            'data.logic_operator.required' => 'Logic operator is required.',
            'data.logic_operator.in' => 'Logic operator must be either AND or OR.',
            'data.expressions.*.type.required' => 'Expression type is required.',
            'data.expressions.*.type.in' => 'Expression type must be field, relationship, or aggregate.',
            'data.expressions.*.data.field.required_if' => 'Field is required for field expressions.',
            'data.expressions.*.data.field.regex' => 'Field must contain only alphanumeric characters, underscores, and dots.',
            'data.expressions.*.data.operator.required_if' => 'Operator is required for field expressions.',
            'data.expressions.*.data.relationship.required_if' => 'Relationship is required for relationship expressions.',
            'data.expressions.*.data.parent_relationship.required_if' => 'Parent relationship is required for relationship expressions.',
            'data.expressions.*.data.type.required_if' => 'Relationship type is required for relationship expressions.',
            'data.expressions.*.data.type.in' => 'Relationship type must be either "has" or "doesnt_have".',
            'data.expressions.*.data.fields.*.field.required' => 'Field is required for related field conditions.',
            'data.expressions.*.data.fields.*.operator.required' => 'Operator is required for related field conditions.',
            'data.expressions.*.data.aggregate_function.required_if' => 'Aggregate function is required for aggregate expressions.',
            'data.expressions.*.data.aggregate_function.in' => 'Aggregate function must be COUNT, SUM, AVG, MIN, or MAX.',
        ];
    }

    public static function validationAttributes(): array
    {
        return [
            'data.logic_operator' => 'logic operator',
            'data.expressions.*.type' => 'expression type',
            'data.expressions.*.data.field' => 'field',
            'data.expressions.*.data.operator' => 'operator',
            'data.expressions.*.data.value' => 'value',
            'data.expressions.*.data.value_start' => 'start value',
            'data.expressions.*.data.value_end' => 'end value',
            'data.expressions.*.data.relationship' => 'relationship',
            'data.expressions.*.data.parent_relationship' => 'parent relationship',
            'data.expressions.*.data.type' => 'relationship type',
            'data.expressions.*.data.fields.*.field' => 'related field',
            'data.expressions.*.data.fields.*.operator' => 'related field operator',
            'data.expressions.*.data.fields.*.value' => 'related field value',
            'data.expressions.*.data.aggregate_function' => 'aggregate function',
        ];
    }

    public static function groupNameRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
            'min:1',
        ];
    }

    public static function logicOperatorRules(): array
    {
        return [
            'required',
            'string',
            Rule::enum(LogicOperator::class),
        ];
    }

    public static function expressionTypeRules(): array
    {
        return [
            'required',
            'string',
            'in:field_expression,relationship_expression,aggregate_expression',
        ];
    }

    public static function fieldExpressionRules(): array
    {
        return [
            'field' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'operator' => [
                'required',
                'string',
            ],
            'value' => [
                'nullable',
                'max:255',
            ],
            'value_start' => [
                'nullable',
                'max:255',
            ],
            'value_end' => [
                'nullable',
                'max:255',
            ],
        ];
    }

    public static function relationshipExpressionRules(): array
    {
        return [
            'relationship' => [
                'required_without:parent_relationship',
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'parent_relationship' => [
                'required_without:relationship',
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'type' => [
                'required',
                'string',
                'in:has,doesnt_have',
            ],
            'fields' => [
                'nullable',
                'array',
            ],
            'fields.*.field' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'fields.*.operator' => [
                'required',
                'string',
            ],
            'fields.*.value' => [
                'nullable',
                'max:255',
            ],
        ];
    }

    public static function aggregateExpressionRules(): array
    {
        return [
            'relationship' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'aggregate_function' => [
                'required',
                'string',
                'in:COUNT,SUM,AVG,MIN,MAX',
            ],
            'field' => [
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_.]+$/',
            ],
            'operator' => [
                'nullable',
                'string',
            ],
            'value' => [
                'nullable',
                'max:255',
            ],
            'value_start' => [
                'nullable',
                'max:255',
            ],
            'value_end' => [
                'nullable',
                'max:255',
            ],
            'aggregate_filters' => [
                'nullable',
                'array',
            ],
            'aggregate_filters_logic_operator' => [
                'nullable',
                'string',
                'in:and,or',
            ],
        ];
    }
}
