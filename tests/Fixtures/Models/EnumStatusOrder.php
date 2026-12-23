<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Padmission\DataLens\Tests\Fixtures\Enums\Status;

/**
 * An order whose status is cast to a labelled enum, on the same table as Order.
 */
class EnumStatusOrder extends Order
{
    protected $table = 'orders';

    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'status' => Status::class,
        ];
    }
}
