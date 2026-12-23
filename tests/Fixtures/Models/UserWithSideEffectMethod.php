<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;

class UserWithSideEffectMethod extends User
{
    protected $table = 'users';

    public static int $approveCalls = 0;

    public function approve(): void
    {
        self::$approveCalls++;
    }

    public function email(): string
    {
        return 'method';
    }

    public function displayName(): Attribute
    {
        return Attribute::get(fn (): string => 'Display ' . $this->name);
    }
}
