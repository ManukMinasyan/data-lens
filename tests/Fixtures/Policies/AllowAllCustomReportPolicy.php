<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

use Padmission\DataLens\Models\CustomReport;

class AllowAllCustomReportPolicy
{
    public function viewAny($user): bool
    {
        return true;
    }

    public function view($user, CustomReport $report): bool
    {
        return true;
    }

    public function create($user): bool
    {
        return true;
    }

    public function update($user, CustomReport $report): bool
    {
        return true;
    }

    public function delete($user, CustomReport $report): bool
    {
        return true;
    }

    public function manageApi($user, CustomReport $report): bool
    {
        return true;
    }

    public function manageSchedules($user, CustomReport $report): bool
    {
        return true;
    }

    public function export($user, CustomReport $report): bool
    {
        return true;
    }
}
