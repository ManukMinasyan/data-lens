<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

class UserWithCustomConnection extends User
{
    protected $connection = 'custom_testing';

    protected $table = 'users';
}
