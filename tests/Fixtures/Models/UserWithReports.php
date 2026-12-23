<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Padmission\DataLens\Models\Traits\InteractsWithReports;

class UserWithReports extends User
{
    use InteractsWithReports;

    protected $table = 'users';

    public function getForeignKey(): string
    {
        return 'user_id';
    }

    public function joiningTable($related, $instance = null): string
    {
        return 'custom_report_user';
    }
}
