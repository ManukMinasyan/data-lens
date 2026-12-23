<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Filters\Table\FilterContext;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

/**
 * Regression tests for nested non-text relationship filter conditions.
 *
 * FilterContext::applyFilter() previously qualified the field name BEFORE
 * picking a strategy. That made FilterTypeResolver receive `users.<column>`,
 * which it cannot resolve — it fell back to TEXT and any non-text operator
 * (date, number) was silently dropped.
 *
 * The fixture columns used here — `dob`, `weight` — are deliberately chosen
 * because their names match NO pattern in
 * FilterTypeResolver::guessTypeFromFieldName(). Columns like `shipped_at`,
 * `total`, `quantity`, etc. are accidentally rescued by the guess list and
 * mask the bug.
 */
describe('RelationshipExpression with nested non-text operator', function () {

    test('applies a nested date condition through a belongsTo relationship', function () {
        $oldUser = User::factory()->create(['dob' => '1970-01-01']);
        $youngUser = User::factory()->create(['dob' => '2000-01-01']);

        $oldUserPost = Post::factory()->create(['user_id' => $oldUser->id]);
        Post::factory()->create(['user_id' => $youngUser->id]);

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
                            'operator' => 'on_or_before',
                            'value' => '1980-01-01',
                        ],
                    ],
                ],
            ],
        ]);

        $query = Post::query();
        (new FilterContext)->applyFilter($query, $filter, Post::class);

        // Quote characters vary by DB driver, so match loosely.
        expect($query->toRawSql())->toMatch("/users.{1,3}\\.\\s*.{0,3}dob.{1,3}\\s*<\\s*'1980-01-02'/i");

        $ids = $query->pluck('posts.id')->all();
        expect($ids)->toHaveCount(1);
        expect($ids[0])->toBe($oldUserPost->id);
    });

    test('applies a nested number condition through a belongsTo relationship', function () {
        $heavyUser = User::factory()->create(['weight' => 200]);
        $lightUser = User::factory()->create(['weight' => 50]);

        $heavyUserPost = Post::factory()->create(['user_id' => $heavyUser->id]);
        Post::factory()->create(['user_id' => $lightUser->id]);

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
                            'field' => 'weight',
                            'operator' => 'greater_than',
                            'value' => 100,
                        ],
                    ],
                ],
            ],
        ]);

        $query = Post::query();
        (new FilterContext)->applyFilter($query, $filter, Post::class);

        expect($query->toRawSql())->toMatch('/users.{1,3}\.\s*.{0,3}weight.{1,3}\s*>\s*100/i');

        $ids = $query->pluck('posts.id')->all();
        expect($ids)->toHaveCount(1);
        expect($ids[0])->toBe($heavyUserPost->id);
    });
});
