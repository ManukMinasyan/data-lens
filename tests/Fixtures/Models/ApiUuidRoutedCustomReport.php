<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Padmission\DataLens\Models\CustomReport;

class ApiUuidRoutedCustomReport extends CustomReport
{
    public function getRouteKeyName(): string
    {
        return 'api_uuid';
    }
}
