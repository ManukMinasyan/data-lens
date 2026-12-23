<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Filters\Table\FilterContext;
use Padmission\DataLens\Tests\Fixtures\Models\Post;

uses(RefreshDatabase::class);

/**
 * Regression test for field-source valueField qualification in relationship filters.
 *
 * When a nested FieldExpression uses valueSource='field', the valueField must be
 * table-qualified the same way field is, or it emits a bare column name that either
 * hits the wrong table or produces an ambiguous-column error.
 */
test('field-source valueField is table-qualified inside a relationship filter', function (): void {
    $filter = RelationshipExpression::from([
        'type' => 'relationship_expression',
        'data' => [
            'relationship' => 'user',
            'parent_relationship' => 'user',
            'condition_type' => 'has',
            'fields' => [
                [
                    'type' => 'field_expression',
                    'data' => [
                        'field' => 'dob',
                        'operator' => 'on_or_after',
                        'value_source' => 'field',
                        'value_field' => 'weight',
                    ],
                ],
            ],
        ],
    ]);

    $query = Post::query();
    (new FilterContext)->applyFilter($query, $filter, Post::class);

    $sql = $query->toRawSql();

    // valueField must be table-qualified as users.weight (quoting varies by driver — match loosely)
    expect($sql)->toMatch('/users.{0,3}\.\s*.{0,3}weight/i');
});
