<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** A relation whose own method narrows rows to the signed-in user. */
class UserWithAssignedOrders extends User
{
    protected $table = 'users';

    public function assignedOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'user_id')->where('orders.id', '>', auth()->id() ?? 0);
    }
}
