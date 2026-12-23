<?php

declare(strict_types=1);

namespace Padmission\DataLens\Policies;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Models\CustomReport;

class DefaultCustomReportPolicy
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
        return $this->isCreator($user, $report);
    }

    public function delete(Model $user, CustomReport $report): bool
    {
        return $this->isCreator($user, $report);
    }

    public function share(Model $user, CustomReport $report): bool
    {
        return $this->isCreator($user, $report);
    }

    public function schedule(Model $user, CustomReport $report): bool
    {
        return $this->isCreator($user, $report);
    }

    private function isCreator(Model $user, CustomReport $report): bool
    {
        return $report->creator_id !== null
            && $report->creator_id === $user->getKey();
    }
}
