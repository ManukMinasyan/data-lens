<?php

declare(strict_types=1);

namespace Padmission\DataLens\Facades;

use Illuminate\Support\Facades\Facade;
use Padmission\DataLens\Services\TimezoneResolver;

/**
 * @method static string getCurrentTimezone()
 * @method static string getEffectiveTimezone($schedule = null)
 *
 * @see TimezoneResolver
 */
class Timezone extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return TimezoneResolver::class;
    }
}
