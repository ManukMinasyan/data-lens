<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Filament\Facades\Filament;
use Filament\Models\Contracts\HasTenants;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether a user currently belongs to a tenant, for code that runs outside a Filament panel.
 */
class TenantMembership
{
    /**
     * Asks canAccessTenant() for users with Filament tenancy, then compares the user's own tenant
     * column. Null when neither can tell.
     */
    public static function check(?Authenticatable $user, string $tenantId): ?bool
    {
        if (! $user instanceof Model) {
            return null;
        }

        if ($user instanceof HasTenants) {
            $tenantModels = self::tenantModels();

            if ($tenantModels !== []) {
                return self::canAccessTenant($user, $tenantModels, $tenantId);
            }
        }

        // Read from the raw attributes: strict models throw for a column they don't have.
        $userTenantId = $user->getAttributes()[Utils::getTenantKeyName()] ?? null;

        if ($userTenantId === null || $userTenantId === '') {
            return null;
        }

        return (string) $userTenantId === $tenantId;
    }

    /**
     * When panels use different tenant models, the ID may name a record in each. The link does not
     * say which, so the user must have access to all of them.
     *
     * @param  list<class-string<Model>>  $tenantModels
     */
    private static function canAccessTenant(HasTenants $user, array $tenantModels, string $tenantId): bool
    {
        $found = false;

        foreach ($tenantModels as $tenantModel) {
            $tenant = $tenantModel::query()->find($tenantId);

            if (! $tenant instanceof Model) {
                continue;
            }

            if (! $user->canAccessTenant($tenant)) {
                return false;
            }

            $found = true;
        }

        return $found;
    }

    /**
     * @return list<class-string<Model>>
     */
    private static function tenantModels(): array
    {
        $models = [];

        foreach (Filament::getPanels() as $panel) {
            $model = $panel->hasPlugin('data-lens') ? $panel->getTenantModel() : null;

            if (is_string($model) && is_subclass_of($model, Model::class)) {
                $models[$model] = $model;
            }
        }

        return array_values($models);
    }
}
