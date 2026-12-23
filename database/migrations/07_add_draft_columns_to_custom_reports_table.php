<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string CREATOR_DRAFT_INDEX = 'dl_reports_creator_draft_idx';

    public function up(): void
    {
        $reports = config('data-lens.table_names.custom_reports', 'custom_reports');
        $summaries = config('data-lens.table_names.custom_report_summaries', 'custom_report_summaries');

        if (! Schema::hasColumn($reports, 'is_draft')) {
            Schema::table($reports, function (Blueprint $blueprint): void {
                $blueprint->boolean('is_draft')->default(false);
            });
        }

        $this->addSelfReference($reports, 'draft_of_id');

        if (! Schema::hasIndex($reports, self::CREATOR_DRAFT_INDEX)) {
            Schema::table($reports, function (Blueprint $blueprint): void {
                $blueprint->index(['creator_id', 'is_draft'], self::CREATOR_DRAFT_INDEX);
            });
        }

        $this->addSelfReference($summaries, 'source_summary_id');
    }

    private function addSelfReference(string $table, string $column): void
    {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->unsignedBigInteger($column)->nullable();
            });
        }

        $hasForeignKey = collect(Schema::getForeignKeys($table))
            ->contains(fn (array $foreignKey): bool => $foreignKey['columns'] === [$column]);

        if ($hasForeignKey) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table, $column): void {
            $blueprint->foreign($column)
                ->references('id')
                ->on($table)
                ->nullOnDelete();
        });
    }
};
