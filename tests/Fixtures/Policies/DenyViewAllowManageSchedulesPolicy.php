<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Policies\DefaultCustomReportPolicy;

class DenyViewAllowManageSchedulesPolicy extends DefaultCustomReportPolicy
{
    public function view($user, CustomReport $report): bool
    {
        return false;
    }

    public function manageSchedules($user, CustomReport $report): bool
    {
        return true;
    }
}
