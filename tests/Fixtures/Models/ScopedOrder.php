<?php

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * An order model carrying a global scope, on the same table as Order.
 *
 * Global scopes are keyed per class, so this leaves Order itself untouched
 * while giving the compiler a related model whose scope decides which rows
 * exist at all. A sub-query built from a raw connection builder applies no
 * scopes, so without an explicit replay this relation resolves rows the
 * application can never read.
 */
class ScopedOrder extends Order
{
    protected $table = 'orders';

    protected static function booted(): void
    {
        static::addGlobalScope('activeOnly', function (Builder $query): void {
            $query->where('orders.status', 'active');
        });
    }
}
