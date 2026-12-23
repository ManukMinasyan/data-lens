<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Illuminate\Console\Command;
use Padmission\DataLens\Support\SchemaStatus;

class CheckSchemaCommand extends Command
{
    protected $signature = 'data-lens:check {--json : Output machine-readable JSON}';

    protected $description = 'Check whether the database schema is up to date with the installed Data Lens version';

    public function handle(): int
    {
        SchemaStatus::flush();
        $missing = SchemaStatus::missing();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'up_to_date' => $missing === [],
                'missing_schema' => $missing,
            ]));

            return $missing === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($missing === []) {
            $this->info('✓ Data Lens schema is up to date.');

            return self::SUCCESS;
        }

        $this->error(sprintf('Data Lens schema is behind: %d expected item(s) missing.', count($missing)));
        $this->newLine();
        $this->table(['Missing schema'], array_map(fn (string $name): array => [$name], $missing));
        $this->newLine();
        $this->line('Run the following to catch up:');
        $this->line('  <fg=yellow>php artisan vendor:publish --tag=data-lens-migrations</>');
        $this->line('  <fg=yellow>php artisan migrate</>');
        $this->line('Or simply: <fg=yellow>php artisan data-lens:upgrade</> then <fg=yellow>php artisan migrate</>');

        return self::FAILURE;
    }
}
