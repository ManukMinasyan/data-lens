<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Filters\Table\FilterContext;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\OrderItem;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

/**
 * Regression tests for nested (multi-segment) non-morph relationship filters.
 *
 * RelationshipFilterStrategy::apply() passed the FULL dotted path to whereHas()
 * — which walks every segment to the leaf model — while ALSO re-applying the
 * trailing segments inside the closure via $remainingPath. For any 2+-segment
 * non-morph path that double-traversed the trailing relation against the
 * already-resolved leaf model: "user.orders" became whereHas('user.orders'),
 * scoping the closure to Order, and the closure then ran whereHas('orders') on
 * Order — throwing "Call to undefined method ...\Order::orders()".
 *
 * The $remainingPath machinery is only correct for the morph branch, where
 * whereHasMorph() consumes just the first segment. The non-morph branch now
 * applies the field filters directly to the leaf-scoped builder.
 */
describe('nested non-morph relationship filter', function (): void {
    test('qualifies fields against the nested self-relation alias', function (): void {
        $matchingUser = User::factory()->create();
        $nonMatchingUser = User::factory()->create();

        $matchingParent = Contact::query()->create(['name' => 'City Alliance TLS']);
        Contact::query()->create([
            'name' => 'Different Child Name',
            'user_id' => $matchingUser->id,
            'parent_id' => $matchingParent->id,
        ]);

        $nonMatchingParent = Contact::query()->create(['name' => 'Different Parent Name']);
        Contact::query()->create([
            'name' => 'City Alliance TLS',
            'user_id' => $nonMatchingUser->id,
            'parent_id' => $nonMatchingParent->id,
        ]);

        $filter = RelationshipExpression::from([
            'type' => 'relationship_expression',
            'data' => [
                'relationship' => 'contacts.parent',
                'condition_type' => 'has',
                'fields' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'name',
                            'operator' => 'equals',
                            'value' => 'City Alliance TLS',
                        ],
                    ],
                ],
            ],
        ]);

        $query = User::query();
        (new FilterContext)->applyFilter($query, $filter, User::class);

        expect($query->pluck('users.id')->all())->toBe([$matchingUser->id]);
    });

    test('applies a has filter across a two-level belongsTo -> hasMany path', function (): void {
        $richUser = User::factory()->create();
        $poorUser = User::factory()->create();

        Order::factory()->create(['user_id' => $richUser->id, 'total' => 200]);
        Order::factory()->create(['user_id' => $poorUser->id, 'total' => 50]);

        $richPost = Post::factory()->create(['user_id' => $richUser->id]);
        Post::factory()->create(['user_id' => $poorUser->id]);

        $filter = RelationshipExpression::from([
            'type' => 'relationship_expression',
            'data' => [
                'relationship' => 'user.orders',
                'condition_type' => 'has',
                'fields' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'total',
                            'operator' => 'greater_than',
                            'value' => 100,
                        ],
                    ],
                ],
            ],
        ]);

        $query = Post::query();
        (new FilterContext)->applyFilter($query, $filter, Post::class);

        // The leaf condition must land scoped to the orders table — proving the
        // path was walked once, not re-traversed onto the leaf model.
        expect($query->toRawSql())->toMatch('/orders.{0,3}\.\s*.{0,3}total.{1,3}\s*>\s*100/i');

        $ids = $query->pluck('posts.id')->all();
        expect($ids)->toHaveCount(1);
        expect($ids[0])->toBe($richPost->id);
    });

    test('applies a doesnt_have filter across the same two-level path', function (): void {
        $richUser = User::factory()->create();
        $poorUser = User::factory()->create();

        Order::factory()->create(['user_id' => $richUser->id, 'total' => 200]);
        Order::factory()->create(['user_id' => $poorUser->id, 'total' => 50]);

        Post::factory()->create(['user_id' => $richUser->id]);
        $poorPost = Post::factory()->create(['user_id' => $poorUser->id]);

        $filter = RelationshipExpression::from([
            'type' => 'relationship_expression',
            'data' => [
                'relationship' => 'user.orders',
                'condition_type' => 'doesnt_have',
                'fields' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'total',
                            'operator' => 'greater_than',
                            'value' => 100,
                        ],
                    ],
                ],
            ],
        ]);

        $query = Post::query();
        (new FilterContext)->applyFilter($query, $filter, Post::class);

        $ids = $query->pluck('posts.id')->all();
        expect($ids)->toHaveCount(1);
        expect($ids[0])->toBe($poorPost->id);
    });

    test('applies a has filter across a three-level belongsTo -> hasMany -> hasMany path', function (): void {
        $bulkUser = User::factory()->create();
        $singleUser = User::factory()->create();

        $bulkOrder = Order::factory()->create(['user_id' => $bulkUser->id]);
        $singleOrder = Order::factory()->create(['user_id' => $singleUser->id]);

        OrderItem::factory()->create(['order_id' => $bulkOrder->id, 'quantity' => 5]);
        OrderItem::factory()->create(['order_id' => $singleOrder->id, 'quantity' => 1]);

        $bulkPost = Post::factory()->create(['user_id' => $bulkUser->id]);
        Post::factory()->create(['user_id' => $singleUser->id]);

        $filter = RelationshipExpression::from([
            'type' => 'relationship_expression',
            'data' => [
                'relationship' => 'user.orders.items',
                'condition_type' => 'has',
                'fields' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'quantity',
                            'operator' => 'greater_than',
                            'value' => 1,
                        ],
                    ],
                ],
            ],
        ]);

        $query = Post::query();
        (new FilterContext)->applyFilter($query, $filter, Post::class);

        // The three-segment path must be walked once to the leaf (order_items),
        // not re-traversed onto it — the old bug threw OrderItem::orders() here.
        expect($query->toRawSql())->toContain('order_items');

        $ids = $query->pluck('posts.id')->all();
        expect($ids)->toHaveCount(1);
        expect($ids[0])->toBe($bulkPost->id);
    });
});
