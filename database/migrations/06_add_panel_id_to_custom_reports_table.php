<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('data-lens.table_names.custom_reports');

        if (Schema::hasColumn($table, 'panel_id')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->string('panel_id', 50)->nullable()->after('creator_id');
        });
    }
};
