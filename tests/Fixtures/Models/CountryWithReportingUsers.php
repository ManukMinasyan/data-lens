<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class CountryWithReportingUsers extends Country
{
    protected $table = 'countries';

    public function users(): HasMany
    {
        return $this->hasMany(UserWithReports::class, 'country_id');
    }
}
