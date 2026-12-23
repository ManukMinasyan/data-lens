<?php

use Illuminate\Support\Facades\Cache;
use Padmission\DataLens\Services\CacheManager;

describe('ClearCacheCommand', function () {
    beforeEach(function () {
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
        CacheManager::clear();
    });

    test('clears all cache with confirmation', function () {
        // Add some test data to cache
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test1', 'value1');
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'test2', 'value2');

        // Run command with confirmation
        $this->artisan('data-lens:clear-cache')
            ->expectsConfirmation('This will clear all Data Lens cache. Continue?', 'yes')
            ->expectsOutput('Clearing all cache types...')
            ->expectsOutput('✓ Cache cleared successfully!')
            ->assertSuccessful();

        // Verify cache is cleared
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test1'))->toBeNull();
        expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'test2'))->toBeNull();
    });

    test('clears all cache with force option', function () {
        // Add some test data to cache
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test1', 'value1');

        // Run command with force option (no confirmation)
        $this->artisan('data-lens:clear-cache --force')
            ->expectsOutput('Clearing all cache types...')
            ->expectsOutput('✓ Cache cleared successfully!')
            ->assertSuccessful();

        // Verify cache is cleared
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test1'))->toBeNull();
    });

    test('clears specific cache type', function () {
        // Add data to different cache types
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test1', 'value1');
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'test2', 'value2');

        // Clear only model_fields cache
        $this->artisan('data-lens:clear-cache --type=model_fields --force')
            ->expectsOutput('Clearing model_fields cache...')
            ->expectsOutput('✓ Cache cleared successfully!')
            ->assertSuccessful();

        // Verify cache is cleared (without tag support, all cache is cleared)
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test1'))->toBeNull();
    });

    test('warns when clearing specific type without tag support', function () {
        // Skip if cache driver supports tags
        if (method_exists(Cache::store(), 'tags')) {
            $this->markTestSkipped('Test requires cache driver without tag support');
        }

        // Add data to cache
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test1', 'value1');

        // Run command and expect warning
        $this->artisan('data-lens:clear-cache --type=model_fields')
            ->expectsOutput('⚠️  Your cache driver does not support clearing specific types.')
            ->expectsOutput('⚠️  This will clear ALL Data Lens cache entries.')
            ->expectsConfirmation('Do you want to continue?', 'yes')
            ->expectsOutput('Clearing model_fields cache...')
            ->expectsOutput('✓ Cache cleared successfully!')
            ->expectsOutput('Note: All Data Lens cache was cleared due to cache driver limitations.')
            ->assertSuccessful();
    });

    test('cancels when user declines warning about tag support', function () {
        // Skip if cache driver supports tags
        if (method_exists(Cache::store(), 'tags')) {
            $this->markTestSkipped('Test requires cache driver without tag support');
        }

        // Run command and decline
        $this->artisan('data-lens:clear-cache --type=model_fields')
            ->expectsOutput('⚠️  Your cache driver does not support clearing specific types.')
            ->expectsOutput('⚠️  This will clear ALL Data Lens cache entries.')
            ->expectsConfirmation('Do you want to continue?', 'no')
            ->expectsOutput('Operation cancelled.')
            ->assertSuccessful();
    });

    test('cancels operation when user declines confirmation', function () {
        // Add some test data
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test1', 'value1');

        // Run command and decline confirmation
        $this->artisan('data-lens:clear-cache')
            ->expectsConfirmation('This will clear all Data Lens cache. Continue?', 'no')
            ->expectsOutput('Operation cancelled.')
            ->assertSuccessful();

        // Verify cache is NOT cleared
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test1'))->toBe('value1');
    });

    test('shows error for invalid cache type', function () {
        $this->artisan('data-lens:clear-cache --type=invalid-type')
            ->expectsOutput('Invalid cache type: invalid-type')
            ->expectsOutput('Valid types: all, ' . implode(', ', CacheManager::CACHE_TYPES))
            ->assertFailed();
    });

    test('displays table with all cache types when clearing all', function () {
        $this->artisan('data-lens:clear-cache --type=all --force')
            ->expectsOutput('Clearing all cache types...')
            ->expectsOutput('✓ Cache cleared successfully!')
            ->expectsTable(
                ['Cache Type', 'Status'],
                collect(CacheManager::CACHE_TYPES)->map(fn ($type) => [$type, 'Cleared'])->toArray()
            )
            ->assertSuccessful();
    });

    test('displays table with single cache type when clearing specific type', function () {
        $this->artisan('data-lens:clear-cache --type=model_fields --force')
            ->expectsOutput('Clearing model_fields cache...')
            ->expectsOutput('✓ Cache cleared successfully!')
            ->expectsTable(
                ['Cache Type', 'Status'],
                [['model_fields', 'Cleared']]
            )
            ->assertSuccessful();
    });
});
