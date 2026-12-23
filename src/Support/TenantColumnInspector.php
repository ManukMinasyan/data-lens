<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Services\CacheManager;
use RuntimeException;

/**
 * The physical schema is the only authority here: `$fillable` and
 * `Model::hasAttribute()` also report casts, accessors and virtual attributes,
 * and a false positive would add a WHERE on a column that does not exist.
 */
class TenantColumnInspector
{
    public static function modelHasTenantColumn(Model $model, ?string $tenantColumnName = null): bool
    {
        $tenantColumnName ??= Utils::getTenantKeyName();
        $tableName = $model->getTable();

        // Resolve the connection once and reuse it for both the cache key and
        // the schema lookup. Keying on the model's raw connection property
        // would let an implicit default share a cache entry with a connection
        // literally named "default" while inspecting a different database.
        try {
            $connection = $model->getConnection();
        } catch (Exception $exception) {
            throw self::inspectionFailed($tableName, $tenantColumnName, $exception);
        }

        $cacheKey = "tenant_col:{$connection->getName()}:{$tableName}:{$tenantColumnName}";

        if (CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $cacheKey) === true) {
            return true;
        }

        // Fail closed: this check gates a tenant-isolation predicate, so an
        // inspection error must abort the query rather than silently run it
        // unscoped — and do not persistently cache `false` so adding a tenant
        // column via migration takes effect immediately.
        try {
            $hasColumn = $connection->getSchemaBuilder()->hasColumn($tableName, $tenantColumnName);
        } catch (Exception $exception) {
            throw self::inspectionFailed($tableName, $tenantColumnName, $exception);
        }

        if ($hasColumn) {
            CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $cacheKey, true);
        }

        return $hasColumn;
    }

    /**
     * Determine whether tenant scoping must be applied when querying $reportingModel.
     *
     * Checks both the native and reporting schemas symmetrically:
     * - If the native table has the tenant column but the reporting table dropped it,
     *   fail closed with RuntimeException.
     * - If the table only exists on the reporting connection and carries the tenant
     *   column there, still return true so reporting-only tables are tenant-scoped.
     */
    public static function shouldApplyTenantScope(
        Model $nativeModel,
        Model $reportingModel,
        ?string $tenantColumnName = null
    ): bool {
        $tenantColumnName ??= Utils::getTenantKeyName();

        $nativeHas = self::modelHasTenantColumn($nativeModel, $tenantColumnName);
        if ($nativeHas) {
            if (! self::modelHasTenantColumn($reportingModel, $tenantColumnName)) {
                throw new RuntimeException(
                    "Reporting connection is missing tenant column {$reportingModel->getTable()}.{$tenantColumnName}."
                );
            }

            return true;
        }

        // If the table does not exist on the native connection at all (a reporting-only
        // table or materialized view), inspect the reporting connection's schema directly
        // so tenant-owned reporting-only tables do not fail open.
        try {
            $nativeTableExists = $nativeModel->getConnection()
                ->getSchemaBuilder()
                ->hasTable($nativeModel->getTable());
        } catch (Exception $exception) {
            throw self::inspectionFailed($nativeModel->getTable(), $tenantColumnName, $exception);
        }

        if (! $nativeTableExists) {
            return self::modelHasTenantColumn($reportingModel, $tenantColumnName);
        }

        return false;
    }

    public static function ensureTenantColumnOnReportingConnection(
        Model $nativeModel,
        Model $reportingModel,
        ?string $tenantColumnName = null
    ): void {
        self::shouldApplyTenantScope($nativeModel, $reportingModel, $tenantColumnName);
    }

    private static function inspectionFailed(string $tableName, string $tenantColumnName, Exception $exception): RuntimeException
    {
        return new RuntimeException(
            "Cannot determine whether {$tableName} has tenant column {$tenantColumnName}.",
            0,
            $exception,
        );
    }
}
