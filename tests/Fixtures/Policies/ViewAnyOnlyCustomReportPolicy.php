<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Policies;

class ViewAnyOnlyCustomReportPolicy
{
    public function viewAny($user): bool
    {
        return true;
    }
}
