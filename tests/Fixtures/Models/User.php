<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;

/**
 * Test user model for through relationship testing
 */
class User extends Model implements Authenticatable, FilamentUser
{
    use AuthenticatableTrait;
    use HasFactory;
    use Notifiable;
    use SoftDeletes;

    protected $guarded = [];

    /**
     * Get the country that the user belongs to.
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /**
     * Get the posts for the user.
     */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    /**
     * Get the orders for the user.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * A constrained one-of-many HasOne, mirroring the shape a consuming app
     * reported the calculated-column bug against. The extra `status` condition
     * plus the `max(id)` aggregate mean a naive
     * `where user_id = users.id limit 1` sub-query resolves a different row,
     * so tests built on this relation catch a "runs but returns the wrong
     * record" regression as well as a hard SQL failure.
     */
    public function currentOrder(): HasOne
    {
        return $this->hasOne(Order::class)->ofMany(['id' => 'max'], function (Builder $query): void {
            $query->where('status', 'active');
        });
    }

    /**
     * A second constrained one-of-many relation whose condition binds a
     * different value than currentOrder(). Two such operands in one expression
     * exercise the binding-ordering logic in
     * CalculatedFieldExpression::toCompiledExpression().
     */
    public function pendingOrder(): HasOne
    {
        return $this->hasOne(Order::class)->ofMany(['id' => 'max'], function (Builder $query): void {
            $query->where('status', 'pending');
        });
    }

    /**
     * Non-ofMany constrained HasOne — the where lives only on the relation
     * query, so compilers that skip mergeConstraintsFrom resolve the wrong row.
     */
    public function activeOrder(): HasOne
    {
        return $this->hasOne(Order::class)->where('status', 'active');
    }

    /**
     * A closure constraint that qualifies its column with the related table
     * name. Laravel stores a closure where as a `Nested` entry holding a child
     * Builder, so a requalifier that only rewrites top-level string values
     * leaves `orders.status` pointing at a table the aliased sub-query no
     * longer exposes (its FROM is `orders as dl_fb_0`).
     */
    public function qualifiedActiveOrder(): HasOne
    {
        return $this->hasOne(Order::class)->where(function (Builder $query): void {
            $query->where('orders.status', 'active');
        });
    }

    /**
     * An ordered non-ofMany HasOne. Ascending on purpose: the fixture inserts
     * the most expensive order first, so a compiler that copies only the
     * relation's wheres emits a bare `limit 1`, resolves that first stored row
     * and disagrees with Eloquent. Descending would have hidden the bug behind
     * insertion order.
     */
    public function cheapestOrder(): HasOne
    {
        return $this->hasOne(Order::class)->orderBy('total');
    }

    /**
     * Points at the same `orders` rows as orders(), but through a model whose
     * global scope hides everything that is not active.
     */
    public function scopedOrder(): HasOne
    {
        return $this->hasOne(ScopedOrder::class, 'user_id')->orderBy('total');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dob' => 'date',
            'weight' => 'decimal:2',
        ];
    }

    /**
     * Determine if the user can access the Filament panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }
}
