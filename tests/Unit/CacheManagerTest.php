<?php

use Illuminate\Support\Facades\Cache;
use Padmission\DataLens\Services\CacheManager;

describe('CacheManager', function () {
    beforeEach(function () {
        Cache::flush();
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
    });

    afterEach(function () {
        // Reset config
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', false);
    });

    test('builds keys with the cache version so an upgrade drops older entries', function () {
        $key = (new ReflectionMethod(CacheManager::class, 'buildKey'))->invoke(null, CacheManager::TYPE_MODEL_RELATIONSHIPS, 'a-key');

        expect($key)->toBe(implode(':', [config('data-lens.cache.prefix', 'data_lens'), CacheManager::KEY_VERSION, CacheManager::TYPE_MODEL_RELATIONSHIPS, 'a-key']));
    });

    test('isEnabled returns true when cache is enabled', function () {
        config()->set('data-lens.cache.enabled', true);
        expect(CacheManager::isEnabled())->toBeTrue();
    });

    test('isEnabled returns false when cache is disabled', function () {
        config()->set('data-lens.cache.enabled', false);
        expect(CacheManager::isEnabled())->toBeFalse();
    });

    test('isEnabled returns false in local environment without force flag', function () {
        app()->detectEnvironment(fn () => 'local');
        config()->set('data-lens.cache.force_in_local', false);
        expect(CacheManager::isEnabled())->toBeFalse();
    });

    test('isEnabled returns true in local environment with force flag', function () {
        app()->detectEnvironment(fn () => 'local');
        config()->set('data-lens.cache.force_in_local', true);
        expect(CacheManager::isEnabled())->toBeTrue();
    });

    test('get and put work correctly', function () {
        $key = 'test_key';
        $value = 'test_value';

        // Put value
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $key, $value);

        // Get value
        $retrieved = CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $key);
        expect($retrieved)->toBe($value);
    });

    test('remember stores and retrieves values', function () {
        $key = 'remember_key';
        $value = 'remembered_value';
        $callCount = 0;

        // First call should execute callback
        $result1 = CacheManager::remember(CacheManager::TYPE_FILTER_TYPE, $key, function () use (&$callCount, $value) {
            $callCount++;

            return $value;
        });

        expect($result1)->toBe($value);
        expect($callCount)->toBe(1);

        // Second call should use cached value
        $result2 = CacheManager::remember(CacheManager::TYPE_FILTER_TYPE, $key, function () use (&$callCount) {
            $callCount++;

            return 'different_value';
        });

        expect($result2)->toBe($value);
        expect($callCount)->toBe(1); // Callback not called again
    });

    test('clear removes all cache when no type specified', function () {
        // Add some cache entries
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'key1', 'value1');
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'key2', 'value2');
        CacheManager::put(CacheManager::TYPE_RELATIONSHIP_CLASS, 'key3', 'value3');

        // Clear all
        CacheManager::clear();

        // Verify all are cleared
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'key1'))->toBeNull();
        expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'key2'))->toBeNull();
        expect(CacheManager::get(CacheManager::TYPE_RELATIONSHIP_CLASS, 'key3'))->toBeNull();
    });

    test('clear removes specific cache type', function () {
        // Add cache entries for different types
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'key1', 'value1');
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'key2', 'value2');

        // Clear only MODEL_FIELDS
        CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);

        // Verify MODEL_FIELDS is cleared
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'key1'))->toBeNull();

        // Note: Without tag support, clearing a specific type clears everything
        // This is a documented limitation
    });

    test('cache respects TTL configuration', function () {
        // Set a very short TTL
        config()->set('data-lens.cache.ttl.model_fields', 1); // 1 second

        $key = 'ttl_test';
        $value = 'ttl_value';

        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $key, $value);

        // Should exist immediately
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $key))->toBe($value);

        // Wait for TTL to expire
        sleep(2);

        // Should be gone
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $key))->toBeNull();
    });

    test('cache operations do nothing when disabled', function () {
        config()->set('data-lens.cache.enabled', false);

        $key = 'disabled_test';
        $value = 'disabled_value';

        // Put should do nothing
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $key, $value);

        // Get should return null
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $key))->toBeNull();

        // Remember should execute callback directly
        $callCount = 0;
        $result = CacheManager::remember(CacheManager::TYPE_MODEL_FIELDS, $key, function () use (&$callCount, $value) {
            $callCount++;

            return $value;
        });

        expect($result)->toBe($value);
        expect($callCount)->toBe(1);

        // Calling remember again should execute callback again (no caching)
        $result2 = CacheManager::remember(CacheManager::TYPE_MODEL_FIELDS, $key, function () use (&$callCount) {
            $callCount++;

            return 'new_value';
        });

        expect($result2)->toBe('new_value');
        expect($callCount)->toBe(2);
    });

    test('cache uses correct prefix', function () {
        config()->set('data-lens.cache.prefix', 'custom_prefix');

        // This test verifies that the cache key includes the prefix
        // We can't directly test the key format, but we can verify isolation
        $key = 'prefix_test';
        $value = 'prefix_value';

        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $key, $value);

        // Change prefix and try to get the same key
        config()->set('data-lens.cache.prefix', 'different_prefix');

        // Should not find the value with different prefix
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $key))->toBeNull();

        // Restore original prefix
        config()->set('data-lens.cache.prefix', 'custom_prefix');

        // Should find the value again
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $key))->toBe($value);
    });

    test('non-tagging cache stores can clear specific types', function () {
        // Force file driver which doesn't support tags
        config()->set('cache.default', 'file');
        config()->set('cache.stores.file.path', storage_path('framework/testing/cache'));

        // Add cache entries for different types
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'fields_key', 'fields_value');
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'filter_key', 'filter_value');
        CacheManager::put(CacheManager::TYPE_MODEL_RELATIONSHIPS, 'rel_key', 'rel_value');

        // Clear only MODEL_FIELDS
        CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);

        // Verify only MODEL_FIELDS is cleared
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'fields_key'))->toBeNull();
        expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'filter_key'))->toBe('filter_value');
        expect(CacheManager::get(CacheManager::TYPE_MODEL_RELATIONSHIPS, 'rel_key'))->toBe('rel_value');
    });

    test('file cache stores use registry for selective clearing', function () {
        // Force file driver which doesn't support tags
        config()->set('cache.default', 'file');
        config()->set('cache.stores.file.path', storage_path('framework/testing/cache'));

        // Verify file driver doesn't support tags
        $store = Cache::store();
        $supportsTagging = method_exists($store, 'supportsTags') && $store->supportsTags();
        expect($supportsTagging)->toBe(false);

        // Add multiple keys to same type
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'key1', 'value1');
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'key2', 'value2');
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'key3', 'value3');

        // Clear only MODEL_FIELDS type
        CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);

        // MODEL_FIELDS should be cleared, but FILTER_TYPE should remain
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'key1'))->toBeNull();
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'key2'))->toBeNull();
        expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'key3'))->toBe('value3');
    });
});
