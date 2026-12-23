<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Copies Data Lens migrations an app has not published yet into its
 * database/migrations directory, so upgrading needs no manual publish step.
 *
 * It runs after `package:discover` (which every Laravel app runs on
 * `composer install` and `composer update`) and before `migrate`. It only acts
 * on apps that already have Data Lens migrations published, so it never
 * installs the package into a project that has not run data-lens:install.
 *
 * Every Data Lens migration checks the schema before changing it, so a copy
 * published twice (for example on a server that does not commit published
 * files) runs as a no-op instead of failing.
 */
class MigrationPublisher
{
    /**
     * Names a migration was published under by earlier releases. A published
     * file under any of them counts as that migration.
     *
     * @var array<string, array<int, string>>
     */
    private const array PREVIOUS_NAMES = [
        '01_create_custom_reports_table' => ['create_custom_reports_table', '001_create_custom_reports_table'],
        '02_create_custom_report_summaries_table' => ['create_custom_report_summaries_table', '002_create_custom_report_summaries_table'],
        '10_add_tenant_share_announced_at_to_custom_reports_table' => ['07_add_tenant_share_announced_at_to_custom_reports_table'],
        '11_create_data_lens_exports_table' => ['07_create_data_lens_exports_table', '10_create_data_lens_exports_table'],
    ];

    public function __construct(
        private ?string $packageMigrationsPath = null,
        private ?string $appMigrationsPath = null,
    ) {
        $this->packageMigrationsPath ??= dirname(__DIR__, 2) . '/database/migrations';
        $this->appMigrationsPath ??= database_path('migrations');
    }

    public static function enabled(): bool
    {
        return (bool) config('data-lens.migrations.auto_publish', true);
    }

    /**
     * Publishes the missing migrations and returns their published file names.
     * Never throws: a read-only filesystem or similar must not fail the
     * Composer run or the migrate command that triggered it.
     *
     * @return array<int, string>
     */
    public function publishMissing(): array
    {
        $published = [];

        try {
            if (! $this->isInstalled()) {
                return [];
            }

            $timestamp = Carbon::now();

            foreach ($this->missing() as $name) {
                $timestamp = $timestamp->addSecond();
                $fileName = $timestamp->format('Y_m_d_His') . "_{$name}.php";

                $this->copyAtomically("{$this->packageMigrationsPath}/{$name}.php", "{$this->appMigrationsPath}/{$fileName}");

                $published[] = $fileName;
            }
        } catch (Throwable) {
            // Stop at the first failure; the migrations already copied stay
            // listed, and the rest are tried again on the next run.
        }

        return $published;
    }

    /**
     * Writes to a temporary file that is not a migration, then renames it, so
     * a failed copy never leaves a partial migration that counts as published.
     */
    private function copyAtomically(string $source, string $destination): void
    {
        $temporary = "{$destination}.tmp";

        try {
            if (! File::copy($source, $temporary) || ! File::move($temporary, $destination)) {
                throw new RuntimeException("Could not publish {$destination}.");
            }
        } finally {
            if (File::exists($temporary)) {
                File::delete($temporary);
            }
        }
    }

    /**
     * Package migrations with no published copy in the app, in run order.
     *
     * @return array<int, string>
     */
    public function missing(): array
    {
        $appFiles = $this->appMigrationFiles();

        return array_values(array_filter(
            $this->packageMigrationNames(),
            fn (string $name): bool => ! $this->isPublished($name, $appFiles),
        ));
    }

    /**
     * Whether the app has published any Data Lens migration, under its current
     * or a previous name.
     */
    public function isInstalled(): bool
    {
        $appFiles = $this->appMigrationFiles();

        foreach ($this->packageMigrationNames() as $name) {
            if ($this->isPublished($name, $appFiles)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $appFiles
     */
    private function isPublished(string $name, array $appFiles): bool
    {
        $names = [$name, ...self::PREVIOUS_NAMES[$name] ?? []];

        foreach ($appFiles as $file) {
            foreach ($names as $candidate) {
                if ($file === "{$candidate}.php" || str_ends_with($file, "_{$candidate}.php")) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function packageMigrationNames(): array
    {
        $names = array_map(
            fn (string $path): string => basename($path, '.php'),
            File::glob("{$this->packageMigrationsPath}/*.php") ?: [],
        );

        sort($names);

        return $names;
    }

    /**
     * @return array<int, string>
     */
    private function appMigrationFiles(): array
    {
        if (! File::isDirectory($this->appMigrationsPath)) {
            return [];
        }

        return array_map(basename(...), File::glob("{$this->appMigrationsPath}/*.php") ?: []);
    }
}
