<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('data-lens.table_names.custom_report_revisions', 'custom_report_revisions');

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->foreignId('custom_report_id')
                ->constrained(config('data-lens.table_names.custom_reports', 'custom_reports'))
                ->cascadeOnDelete();
            $blueprint->json('definition');
            $blueprint->json('change_summary');
            $blueprint->unsignedBigInteger('created_by')->nullable();
            $blueprint->timestamps();
        });
    }
};
