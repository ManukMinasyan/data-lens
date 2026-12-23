<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Padmission\DataLens\Support\SchemaStatus;

/**
 * Publishes any newly added migrations and clears caches. New migrations are
 * also published automatically after package:discover and before migrate (see
 * MigrationPublisher), so this is for apps that turned that off. It intentionally does NOT run
 * migrations — that belongs in your deploy pipeline — but it tells you when a
 * migrate is needed.
 */
class UpgradeCommand extends Command
{
    protected $signature = 'data-lens:upgrade {--force : Overwrite existing published files}';

    protected $description = 'Sync Data Lens published resources after an upgrade (publish new migrations, clear caches)';

    public function handle(): int
    {
        $this->info('Upgrading Data Lens published resources...');

        Artisan::call('vendor:publish', array_filter([
            '--tag' => 'data-lens-migrations',
            '--force' => $this->option('force') ?: null,
        ]), $this->getOutput());

        Artisan::call('data-lens:clear-cache', ['--force' => true], $this->getOutput());

        SchemaStatus::flush();
        $missing = SchemaStatus::missing();

        $this->newLine();

        if ($missing === []) {
            $this->info('✓ Data Lens is up to date.');

            return self::SUCCESS;
        }

        $this->warn(sprintf(
            'Data Lens schema is behind (%d item(s) missing: %s). Run "php artisan migrate" to apply pending migrations.',
            count($missing),
            implode(', ', $missing),
        ));

        return self::SUCCESS;
    }
}
