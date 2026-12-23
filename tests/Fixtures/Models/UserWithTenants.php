<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** A Filament tenancy user whose memberships a test can change. */
class UserWithTenants extends User implements HasTenants
{
    protected $table = 'users';

    /** @var list<int> */
    public static array $tenantIds = [];

    public function canAccessTenant(Model $tenant): bool
    {
        return in_array($tenant->getKey(), static::$tenantIds, true);
    }

    public function getTenants(Panel $panel): array | Collection
    {
        return Tenant::query()->findMany(static::$tenantIds);
    }
}
