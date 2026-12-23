<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('data-lens.table_names.custom_reports');

        if (! Schema::hasColumn($table, 'tenant_share_announced_at')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->timestamp('tenant_share_announced_at')->nullable()->after('shared_with_tenant');
            });
        }

        // Reports already shared with their tenant were announced when they were shared (or shared
        // before announcements existed), so turning sharing off and on again must not announce them.
        // MySQL commits the ALTER on its own, so the backfill runs even when the column already
        // exists: a retry after a failed backfill still marks the reports it missed.
        DB::table($table)
            ->where('shared_with_tenant', true)
            ->whereNull('tenant_share_announced_at')
            ->update(['tenant_share_announced_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
    }
};
