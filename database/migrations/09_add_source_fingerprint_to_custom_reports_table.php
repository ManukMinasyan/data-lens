<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $reports = config('data-lens.table_names.custom_reports', 'custom_reports');

        if (! Schema::hasColumn($reports, 'source_fingerprint')) {
            Schema::table($reports, function (Blueprint $blueprint): void {
                $blueprint->string('source_fingerprint', 64)->nullable();
            });
        }
    }
};
