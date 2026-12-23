<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user whose to-many orders relationship yields enum-cast statuses.
 */
class UserWithEnumStatusOrders extends User
{
    protected $table = 'users';

    public function enumStatusOrders(): HasMany
    {
        return $this->hasMany(EnumStatusOrder::class, 'user_id');
    }
}
