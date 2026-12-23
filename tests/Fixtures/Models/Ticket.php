<?php

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Tests\Fixtures\Enums\Priority;

class Ticket extends Model
{
    protected $fillable = ['subject', 'priority', 'is_open', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'priority' => Priority::class,
            'is_open' => 'boolean',
        ];
    }
}
