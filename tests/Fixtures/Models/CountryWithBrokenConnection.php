<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Points at a connection that is not configured, so schema inspection cannot
 * run at all. Tenant-column detection must fail closed here — a query built
 * without the tenant predicate would silently cross tenant boundaries.
 */
class CountryWithBrokenConnection extends Model
{
    protected $table = 'countries';

    protected $connection = 'data_lens_missing_connection';

    protected $fillable = ['name', 'code'];
}
