<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Reports whether the host database has the schema the installed package
 * version requires, so we can warn a consumer who upgraded the Composer
 * package but has not run the new migrations.
 *
 * We check the schema directly (tables/columns) rather than comparing migration
 * file names against the migrations table. File-name matching is unreliable
 * across a package's own history of renamed/squashed migrations — a consumer
 * who installed an older version may have the same tables recorded under
 * different migration names. The schema is the source of truth.
 */
class SchemaStatus
{
    private static ?array $missingCache = null;

    /**
     * Schema the current package version depends on. Keep this to columns the
     * runtime code actually reads/writes (a missing one breaks the package);
     * add an entry when a migration introduces such a column.
     *
     * @return array<string, array<int, string>> table => required columns ([] = table existence only)
     */
    private static function expectations(): array
    {
        return [
            (string) config('data-lens.table_names.custom_reports', 'custom_reports') => [
                'shared_with_tenant',
                'panel_id',
                'tenant_share_announced_at',
                'is_draft',
                'draft_of_id',
                'source_fingerprint',
            ],
            (string) config('data-lens.table_names.data_lens_exports', 'data_lens_exports') => [
                'processed_parts',
                'report_fingerprint',
            ],
            (string) config('data-lens.table_names.custom_report_summaries', 'custom_report_summaries') => [
                'source_summary_id',
            ],
            (string) config('data-lens.table_names.custom_report_revisions', 'custom_report_revisions') => [],
        ];
    }

    /**
     * @return array<int, string> Human-readable missing schema items ("table foo", "foo.bar").
     */
    public static function missing(): array
    {
        if (self::$missingCache !== null) {
            return self::$missingCache;
        }

        try {
            $missing = [];

            foreach (self::expectations() as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    $missing[] = "table {$table}";

                    continue;
                }

                foreach ($columns as $column) {
                    if (! Schema::hasColumn($table, $column)) {
                        $missing[] = "{$table}.{$column}";
                    }
                }
            }

            return self::$missingCache = $missing;
        } catch (Throwable) {
            // Database unreachable / not migrated yet — don't cry wolf.
            return self::$missingCache = [];
        }
    }

    public static function isBehind(): bool
    {
        return self::missing() !== [];
    }

    public static function flush(): void
    {
        self::$missingCache = null;
    }
}
