<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Models\CustomReport;

/** Defines view and update but not schedule. */
class ViewAndUpdateCustomReportPolicy
{
    public function view(Model $user, CustomReport $report): bool
    {
        return $report->isAccessibleBy($user);
    }

    public function update(Model $user, CustomReport $report): bool
    {
        return (string) $report->creator_id === (string) $user->getKey();
    }
}
