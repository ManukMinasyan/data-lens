<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Models\CustomReport;

/** Defines only view: nothing answers update, schedule or the Data Lens management abilities. */
class ViewOnlyCustomReportPolicy
{
    public function view(Model $user, CustomReport $report): bool
    {
        return $report->isAccessibleBy($user);
    }
}
