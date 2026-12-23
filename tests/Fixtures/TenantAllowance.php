<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures;

class TenantAllowance
{
    public static bool $allowed = false;

    public static function allows(): bool
    {
        return self::$allowed;
    }
}
