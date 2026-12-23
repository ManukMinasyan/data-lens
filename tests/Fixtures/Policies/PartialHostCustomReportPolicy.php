<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Models\CustomReport;

/**
 * A host policy written against the documented abilities only: it defines
 * view/update/schedule but none of manageSchedules, manageApi or createSummary.
 */
class PartialHostCustomReportPolicy
{
    public function viewAny(Model $user): bool
    {
        return true;
    }

    public function view(Model $user, CustomReport $report): bool
    {
        return $report->isAccessibleBy($user);
    }

    public function create(Model $user): bool
    {
        return true;
    }

    public function update(Model $user, CustomReport $report): bool
    {
        return (string) $report->creator_id === (string) $user->getKey();
    }

    public function delete(Model $user, CustomReport $report): bool
    {
        return $this->update($user, $report);
    }

    public function share(Model $user, CustomReport $report): bool
    {
        return $this->update($user, $report);
    }

    public function schedule(Model $user, CustomReport $report): bool
    {
        return $this->update($user, $report);
    }
}
