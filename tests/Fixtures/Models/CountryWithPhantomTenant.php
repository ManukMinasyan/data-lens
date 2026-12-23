<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Claims a tenant column in $fillable that the `countries` table does not
 * have. Tenant-column detection must trust the physical schema, not the
 * model's own claims — constraining on this phantom column would break every
 * query over the model.
 */
class CountryWithPhantomTenant extends Model
{
    protected $table = 'countries';

    protected $fillable = ['name', 'code', 'tenant_id'];
}
