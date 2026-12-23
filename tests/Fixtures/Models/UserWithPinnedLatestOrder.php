<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasOne;

class UserWithPinnedLatestOrder extends User
{
    protected $table = 'users';

    public function latestPinnedOrder(): HasOne
    {
        return $this->hasOne(OrderOnApplicationConnection::class, 'user_id')->latestOfMany();
    }
}
