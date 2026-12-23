<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Resources;

use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;

class LeakyViewCustomReport extends ViewCustomReport
{
    protected static string $resource = LeakyCustomReportResource::class;
}
