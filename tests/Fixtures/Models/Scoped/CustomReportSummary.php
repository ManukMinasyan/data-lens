<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models\Scoped;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Models\CustomReportSummary as BaseCustomReportSummary;

class CustomReportSummary extends BaseCustomReportSummary
{
    protected static function booted(): void
    {
        static::addGlobalScope('visibleReport', fn (Builder $query) => $query->whereHas('customReport'));
    }
}
