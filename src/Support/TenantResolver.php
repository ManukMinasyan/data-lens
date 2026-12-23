<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Exception;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Exceptions\MissingTenantException;
use Stancl\Tenancy\Tenancy;

class TenantResolver
{
    /**
     * Explicit tenant override bound by ExportContext (takes precedence over
     * host custom resolvers while an export job is executing).
     */
    private static ?string $overrideTenantId = null;

    public static function setOverrideTenantId(string | int | null $tenantId): void
    {
        self::$overrideTenantId = $tenantId !== null && $tenantId !== '' ? (string) $tenantId : null;
    }

    public static function getOverrideTenantId(): ?string
    {
        return self::$overrideTenantId;
    }

    /**
     * Get the current tenant ID using a layered approach
     *
     * @return string|null The tenant ID or null if not in a tenant context
     */
    public static function getTenantId(): ?string
    {
        if (! Utils::isTenantEnabled()) {
            return null;
        }

        // 0. Explicit ExportContext override takes highest priority
        if (self::$overrideTenantId !== null && self::$overrideTenantId !== '') {
            return self::$overrideTenantId;
        }

        // 1. Try custom resolver first (highest priority)
        if (($id = self::tryCustomResolver()) !== null && $id !== '') {
            return $id;
        }

        // 2. Try Laravel Context (for queued jobs, etc)
        if (($id = self::tryLaravelContext()) !== null && $id !== '') {
            return $id;
        }

        // 3. Try Filament tenant
        if (($id = self::tryFilamentTenant()) !== null && $id !== '') {
            return $id;
        }

        // 4. Try popular tenant packages
        if (($id = self::tryTenantPackages()) !== null && $id !== '') {
            return $id;
        }

        // No tenant ID found - this is OK for non-tenant contexts
        return null;
    }

    /**
     * The tenant a query on a tenant-owned table must be limited to. Null only
     * where the host allows querying across tenants.
     */
    public static function tenantIdForQuery(): ?string
    {
        $tenantId = self::getTenantId();

        if ($tenantId !== null) {
            return $tenantId;
        }

        if (self::allowsQueryingWithoutTenant()) {
            return null;
        }

        throw new MissingTenantException;
    }

    /**
     * Null when the model's table needs no tenant filter here.
     */
    private static function tenantIdForModel(Model $model): ?string
    {
        if (! Utils::isTenantEnabled() || ! TenantColumnInspector::modelHasTenantColumn($model)) {
            return null;
        }

        return self::tenantIdForQuery();
    }

    public static function constrainQueryToCurrentTenant(Builder $query): void
    {
        $model = $query->getModel();
        $tenantId = self::tenantIdForModel($model);

        if ($tenantId !== null) {
            $query->where($model->qualifyColumn(Utils::getTenantKeyName()), $tenantId);
        }
    }

    /**
     * True only where a query on a tenant-owned table would be refused.
     */
    public static function refusesQueryWithoutTenant(): bool
    {
        return Utils::isTenantEnabled() && self::getTenantId() === null && ! self::allowsQueryingWithoutTenant();
    }

    private static function allowsQueryingWithoutTenant(): bool
    {
        $allowance = config('data-lens.tenant_context.allow_without_tenant');

        return is_callable($allowance) && $allowance() === true;
    }

    /**
     * Try to get tenant ID from custom resolver
     */
    private static function tryCustomResolver(): ?string
    {
        $resolver = config('data-lens.cache.tenant_resolver');

        if (! $resolver || ! is_callable($resolver)) {
            return null;
        }

        try {
            $id = $resolver();
            if ($id !== null && $id !== '') {
                return (string) $id;
            }
        } catch (Exception $e) {
            if (config('app.debug')) {
                Log::debug('Data Lens tenant resolver failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return null;
    }

    /**
     * Try to get tenant ID from Laravel Context
     */
    private static function tryLaravelContext(): ?string
    {
        if (! class_exists(Context::class)) {
            return null;
        }

        $contextKey = config('data-lens.tenant_context.key', 'tenant_id');

        $id = Context::get($contextKey);
        if ($id !== null && $id !== '') {
            return (string) $id;
        }

        return null;
    }

    /**
     * Try to get tenant ID from Filament
     */
    private static function tryFilamentTenant(): ?string
    {
        if (! class_exists(Filament::class)) {
            return null;
        }

        try {
            $tenant = Filament::getTenant();
            if ($tenant) {
                $id = $tenant->getKey();
                if ($id !== null && $id !== '') {
                    return (string) $id;
                }
            }
        } catch (Exception) {
            // Not in Filament context or tenant not set
        }

        return null;
    }

    /**
     * Try to get tenant ID from popular tenant packages
     */
    private static function tryTenantPackages(): ?string
    {
        // Spatie Laravel Multitenancy
        if (function_exists('tenant')) {
            $tenant = tenant();
            if ($tenant) {
                if (isset($tenant->id)) {
                    $id = $tenant->id;
                    if ($id !== null && $id !== '') {
                        return (string) $id;
                    }
                }
                if (method_exists($tenant, 'getKey')) {
                    $id = $tenant->getKey();
                    if ($id !== null && $id !== '') {
                        return (string) $id;
                    }
                }
            }
        }

        // Tenancy for Laravel (archtechx/tenancy)
        if (class_exists(Tenancy::class)) {
            try {
                $tenant = app(Tenancy::class)->tenant;
                if ($tenant) {
                    $id = $tenant->getTenantKey();
                    if ($id !== null && $id !== '') {
                        return (string) $id;
                    }
                }
            } catch (Exception) {
                // Tenancy not initialized
            }
        }

        return null;
    }

    /**
     * Set the tenant ID in Laravel Context
     * Useful for queued jobs and background processes
     */
    public static function setTenantContext(string | int $tenantId): void
    {
        if (! Utils::isTenantEnabled()) {
            return;
        }

        if (class_exists(Context::class)) {
            $contextKey = config('data-lens.tenant_context.key', 'tenant_id');
            Context::add($contextKey, (string) $tenantId);
        }
    }

    /**
     * Clear tenant from Laravel Context
     */
    public static function clearTenantContext(): void
    {
        if (class_exists(Context::class)) {
            $contextKey = config('data-lens.tenant_context.key', 'tenant_id');
            Context::forget($contextKey);
        }
    }
}
