<?php

declare(strict_types=1);

namespace Padmission\DataLens\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Models\CustomReport;

interface UserFilterContract
{
    public function __invoke(Builder $query, ?CustomReport $report): Builder;
}
