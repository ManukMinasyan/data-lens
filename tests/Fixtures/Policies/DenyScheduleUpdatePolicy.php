<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

use Illuminate\Database\Eloquent\Model;

/** A host policy on the schedule model: anyone may list and create, nobody may edit. */
class DenyScheduleUpdatePolicy
{
    public static bool $allowViewAny = true;

    public function viewAny(Model $user): bool
    {
        return self::$allowViewAny;
    }

    public function create(Model $user): bool
    {
        return true;
    }

    public function update(Model $user, Model $schedule): bool
    {
        return false;
    }
}
