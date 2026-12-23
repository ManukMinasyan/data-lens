<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Policies\DefaultCustomReportPolicy;

class DenyManageSchedulesPolicy extends DefaultCustomReportPolicy
{
    public function manageSchedules($user, CustomReport $report): bool
    {
        return false;
    }
}
