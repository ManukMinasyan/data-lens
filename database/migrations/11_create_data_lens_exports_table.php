<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('data-lens.table_names.data_lens_exports', 'data_lens_exports');

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('custom_report_id')
                    ->constrained(config('data-lens.table_names.custom_reports'))
                    ->cascadeOnDelete();
                $table->nullableMorphs('user');
                $table->string('tenant_key')->nullable()->index();
                $table->string('format', 10);
                $table->string('status', 20)->index();
                $table->unsignedBigInteger('total_rows')->default(0);
                $table->unsignedBigInteger('processed_rows')->default(0);
                $table->json('processed_parts')->nullable();
                $table->string('report_fingerprint', 64)->nullable();
                $table->string('batch_id')->nullable();
                $table->string('file_path')->nullable();
                $table->string('error', 500)->nullable();
                $table->timestamps();
                $table->index(['custom_report_id', 'status']);
            });

            return;
        }

        if (! Schema::hasColumn($tableName, 'processed_parts')) {
            Schema::table($tableName, function (Blueprint $blueprint): void {
                $blueprint->json('processed_parts')->nullable();
            });
        }

        if (! Schema::hasColumn($tableName, 'report_fingerprint')) {
            Schema::table($tableName, function (Blueprint $blueprint): void {
                $blueprint->string('report_fingerprint', 64)->nullable();
            });
        }
    }
};
