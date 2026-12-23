<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Padmission\DataLens\Services\CacheManager;

class ClearCacheCommand extends Command
{
    protected $signature = 'data-lens:clear-cache
                            {--type=all : The type of cache to clear (all, relationship_class, relationship_type, model_relationships, model_fields, filter_type)}
                            {--force : Skip confirmation}';

    protected $description = 'Clear Data Lens cache';

    public function handle(): int
    {
        $type = $this->option('type');

        if ($type !== 'all' && ! in_array($type, CacheManager::CACHE_TYPES, true)) {
            $this->error(sprintf('Invalid cache type: %s', $type));
            $this->line('Valid types: all, ' . implode(', ', CacheManager::CACHE_TYPES));

            return self::FAILURE;
        }

        $this->cacheDriverSupportsTypes();

        if (! $this->option('force') && ! $this->confirmCacheClear($type)) {
            $this->info('Operation cancelled.');

            return self::SUCCESS;
        }

        $this->info($type === 'all' ? 'Clearing all cache types...' : "Clearing {$type} cache...");

        try {
            CacheManager::clear($type === 'all' ? null : $type);
            $this->info('✓ Cache cleared successfully!');

            $this->displayResults($type);

            return self::SUCCESS;
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function cacheDriverSupportsTypes(): bool
    {
        return method_exists(Cache::store(), 'tags');
    }

    private function confirmCacheClear(string $type): bool
    {
        $message = $type === 'all'
            ? 'This will clear all Data Lens cache. Continue?'
            : "This will clear the {$type} cache. Continue?";

        return $this->confirm($message);
    }

    private function displayResults(string $type): void
    {
        $rows = $type === 'all'
            ? array_map(fn (string $cacheType): array => [$cacheType, '<fg=green>Cleared</>'], CacheManager::CACHE_TYPES)
            : [[$type, '<fg=green>Cleared</>']];

        $this->table(['Cache Type', 'Status'], $rows);
    }
}
