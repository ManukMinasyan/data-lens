<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Padmission\DataLens\Models\CustomReportSummary;

class CustomReportSummaryWithVisible extends CustomReportSummary
{
    protected $table = 'custom_report_summaries';

    protected $visible = ['id', 'name'];
}
