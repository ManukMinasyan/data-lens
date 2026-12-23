<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

/**
 * An order that pins the application connection, as a host model with its own $connection does.
 */
class OrderOnApplicationConnection extends Order
{
    protected $connection = 'testing';

    protected $table = 'orders';
}
