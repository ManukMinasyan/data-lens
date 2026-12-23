<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sibling-row tests need two custom_fields rows sharing a code (one per form
 * section/version) — the shape relaticle/custom-fields#198 will eventually
 * allow generally by widening the package's own unique key to also include
 * custom_field_section_id. The installed package version (^3.0, Packagist)
 * still enforces the narrower unique(code, entity_type[, tenant_id]), which
 * blocks that shape outright.
 *
 * Widening this per-test via Schema::dropUnique()/unique() inside the test
 * body doesn't work: MySQL DDL implicitly commits the surrounding
 * transaction, so RefreshDatabase's rollBack() after the test silently
 * no-ops and every row inserted since the transaction began — including
 * TestCase::createTestUser(), unrelated to custom fields entirely — leaks
 * into the next test. Widening the constraint once here, before any
 * per-test transaction exists, avoids that failure mode entirely.
 *
 * Sorts after `create_custom_fields_table`, so the table exists by now.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('custom-fields.database.table_names.custom_fields');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'custom_field_section_id')) {
            return;
        }

        $narrowColumns = ['code', 'entity_type'];
        $narrowIndexName = $this->defaultIndexName($table, $narrowColumns);
        $wideColumns = [...$narrowColumns, 'custom_field_section_id'];
        $wideIndexName = 'cf_code_entity_section_unique_test';

        $existingIndexes = collect(Schema::getIndexes($table))->pluck('name');

        Schema::table($table, function (Blueprint $blueprint) use ($existingIndexes, $narrowIndexName, $wideColumns, $wideIndexName): void {
            if ($existingIndexes->contains($narrowIndexName)) {
                $blueprint->dropUnique($narrowIndexName);
            }

            if (! $existingIndexes->contains($wideIndexName)) {
                $blueprint->unique($wideColumns, $wideIndexName);
            }
        });
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function defaultIndexName(string $table, array $columns): string
    {
        return strtolower($table . '_' . implode('_', $columns) . '_unique');
    }
};
