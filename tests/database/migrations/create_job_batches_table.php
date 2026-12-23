<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The package doesn't ship this table (a host app creates it via
 * `php artisan queue:batches-table`), but a real Bus::batch() integration
 * test needs it. Created here, as a normal migration, so it runs during
 * RefreshDatabase's migrate:fresh step, outside of any per-test
 * transaction. Creating it lazily inside a test via Schema::create() would
 * run DDL against MySQL mid-transaction, which is a real, documented risk
 * to that test's transactional rollback regardless of whether it happens
 * to be observed on any particular MySQL version/config.
 *
 * Guarded because this file's directory is registered per test-application
 * bootstrap in this suite; hasTable() keeps a repeat pass over an
 * already-migrated schema harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_batches')) {
            return;
        }

        Schema::create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }
};
