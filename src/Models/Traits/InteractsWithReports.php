<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models\Traits;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Padmission\DataLens\DataLens;

trait InteractsWithReports
{
    public function reports(): BelongsToMany
    {
        return $this->belongsToMany(DataLens::customReportModel());
    }
}
