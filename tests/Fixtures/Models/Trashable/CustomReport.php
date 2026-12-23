<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models\Trashable;

use Illuminate\Database\Eloquent\SoftDeletes;
use Padmission\DataLens\Models\CustomReport as BaseCustomReport;

class CustomReport extends BaseCustomReport
{
    use SoftDeletes;
}
