<?php

declare(strict_types=1);

namespace Padmission\DataLens\Facades;

use Illuminate\Support\Facades\Facade;
use Padmission\DataLens\DataLens;

/**
 * @see DataLens
 */
class CustomReports extends Facade
{
    protected static function getFacadeAccessor()
    {
        return DataLens::class;
    }
}
