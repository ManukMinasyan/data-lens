<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Support\Utils;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('data-lens.table_names.custom_reports');

        if (! Schema::hasColumn($table, 'shared_with_tenant')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->boolean('shared_with_tenant')->nullable()->default(null);
            });
        }

        if (Utils::isTenantEnabled()) {
            $tenantKey = Utils::getTenantKeyName();
            $indexName = "{$table}_{$tenantKey}_shared_with_tenant_index";

            // Match by columns: PostgreSQL truncates names over 63 bytes, so a long
            // table name would not match the stored index name on a second run.
            if (Schema::hasIndex($table, [$tenantKey, 'shared_with_tenant'])) {
                return;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($tenantKey, $indexName): void {
                $blueprint->index([$tenantKey, 'shared_with_tenant'], $indexName);
            });
        }
    }
};
