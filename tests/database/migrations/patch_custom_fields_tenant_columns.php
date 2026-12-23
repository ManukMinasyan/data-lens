<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The custom-fields package only creates its tenant column when multi-tenancy is
 * enabled at migration time, and the suite migrates with it off. Tests that need
 * the multi-tenant shape must not add the column themselves: DDL inside a test
 * implicitly commits the RefreshDatabase transaction on MySQL, and it lands after
 * Eloquent has already memoised the table's column list in Model::$guardableColumns,
 * which then silently discards `tenant_id` from every mass assignment.
 *
 * Sorts after `create_custom_fields_table`, so the tables exist by now.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenantColumn = config('custom-fields.database.column_names.tenant_foreign_key');

        if (blank($tenantColumn)) {
            return;
        }

        $tables = [
            config('custom-fields.database.table_names.custom_fields'),
            config('custom-fields.database.table_names.custom_field_sections'),
            config('custom-fields.database.table_names.custom_field_values'),
        ];

        foreach (array_filter($tables) as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, $tenantColumn)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($tenantColumn): void {
                $blueprint->unsignedBigInteger($tenantColumn)->nullable()->index();
            });
        }
    }
};
