<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Context;
use ReflectionProperty;
use Relaticle\CustomFields\Enums\CustomFieldsFeature;
use Relaticle\CustomFields\FeatureSystem\FeatureManager;
use Relaticle\CustomFields\Services\TenantContextService;

/**
 * Applies the custom-fields tenant constraint to a hand-built query.
 *
 * The package enforces tenancy through a global scope on CustomFieldValue, so
 * any subquery built with DB::table() silently bypasses it. Where the query
 * shape makes an Eloquent builder impractical — the aggregate subqueries join a
 * related table that also carries tenant_id, which would make the scope's
 * unqualified `tenant_id` predicate ambiguous — this applies the same
 * constraint, explicitly qualified.
 */
class CustomFieldTenantConstraint
{
    public static function apply(Builder $query, string $valuesTableAlias): Builder
    {
        $tenantId = self::currentTenantId();

        if ($tenantId === null) {
            return $query;
        }

        return $query->where(
            $valuesTableAlias . '.' . self::tenantColumn(),
            $tenantId,
        );
    }

    /**
     * The acting tenant, for use in cache keys that must not be shared across
     * tenants. Null when multi-tenancy is off or no tenant is in context.
     */
    public static function boundTenantId(): null | int | string
    {
        // Mirrors TenantContextService::TENANT_ID_KEY, which is private. getCurrentTenantId() would return the Filament fallback instead.
        return Context::getHidden('custom_fields_tenant_id');
    }

    public static function boundTenantResolver(): ?Closure
    {
        if (! property_exists(TenantContextService::class, 'tenantResolver')) {
            return null;
        }

        // TenantContextService has no getter, and a host resolver outranks setTenantId(), so it must be swapped and put back.
        $resolver = (new ReflectionProperty(TenantContextService::class, 'tenantResolver'))->getValue();

        return $resolver instanceof Closure ? $resolver : null;
    }

    public static function bindTenant(int | string $tenantId): void
    {
        if (method_exists(TenantContextService::class, 'setTenantId')) {
            TenantContextService::setTenantId($tenantId);
        }

        if (method_exists(TenantContextService::class, 'setTenantResolver')) {
            TenantContextService::setTenantResolver(fn (): int | string => $tenantId);
        }
    }

    public static function restoreBinding(null | int | string $tenantId, ?Closure $resolver): void
    {
        if (method_exists(TenantContextService::class, 'setTenantId')) {
            TenantContextService::setTenantId($tenantId);
        }

        if ($resolver instanceof Closure) {
            if (method_exists(TenantContextService::class, 'setTenantResolver')) {
                TenantContextService::setTenantResolver($resolver);
            }
        } elseif (method_exists(TenantContextService::class, 'clearTenantResolver')) {
            TenantContextService::clearTenantResolver();
        }
    }

    public static function currentTenantKey(): null | int | string
    {
        return self::currentTenantId();
    }

    private static function currentTenantId(): null | int | string
    {
        if (! self::multiTenancyEnabled()) {
            return null;
        }

        if (class_exists(TenantContextService::class)) {
            $tenantId = TenantContextService::getCurrentTenantId();

            if ($tenantId !== null && $tenantId !== '') {
                return $tenantId;
            }
        }

        // Fall back to Data Lens's tenant resolver so queued exports and API
        // requests stay tenant-scoped even if TenantContextService wasn't set.
        if (Utils::isTenantEnabled()) {
            return TenantResolver::getTenantId();
        }

        return null;
    }

    private static function multiTenancyEnabled(): bool
    {
        if (! class_exists(FeatureManager::class)) {
            return false;
        }

        return FeatureManager::isEnabled(
            CustomFieldsFeature::SYSTEM_MULTI_TENANCY,
        );
    }

    private static function tenantColumn(): string
    {
        return (string) config('custom-fields.database.column_names.tenant_foreign_key', 'tenant_id');
    }
}
