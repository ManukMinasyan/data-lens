<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Padmission\DataLens\Models\CustomReportSummary;

class CustomReportSummaryWithAppends extends CustomReportSummary
{
    protected $table = 'custom_report_summaries';

    protected $appends = ['display_name'];

    protected $hidden = ['cache_enabled'];

    public function getDisplayNameAttribute(): string
    {
        return 'Summary ' . $this->name;
    }
}
