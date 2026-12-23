<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Services\CacheManager;

describe('CacheManager multi-tenant support', function () {
    beforeEach(function () {
        Cache::flush();
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
        config()->set('data-lens.tenant_aware', true);

        // Clear any context
        if (class_exists(Context::class)) {
            Context::flush();
        }
    });

    afterEach(function () {
        config()->set('data-lens.tenant_aware', false);
        config()->set('data-lens.cache.tenant_resolver', null);
        if (class_exists(Context::class)) {
            Context::flush();
        }
    });

    test('includes tenant ID in cache keys when tenant is set via custom resolver', function () {
        // Set up custom resolver
        config()->set('data-lens.cache.tenant_resolver', fn () => '123');

        // Store value
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test_key', 'tenant_123_value');

        // Verify it can be retrieved with same tenant
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test_key'))->toBe('tenant_123_value');

        // Change tenant
        config()->set('data-lens.cache.tenant_resolver', fn () => '456');

        // Should not get the other tenant's value
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test_key'))->toBeNull();

        // Set value for second tenant
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test_key', 'tenant_456_value');

        // Switch back to first tenant
        config()->set('data-lens.cache.tenant_resolver', fn () => '123');

        // Should still have first tenant's value
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test_key'))->toBe('tenant_123_value');
    });

    test('keeps a tenant with id 0 apart from requests with no tenant', function () {
        CacheManager::put(CacheManager::TYPE_SUMMARY_DATA, 'test_key', 'all_tenants_value');

        config()->set('data-lens.cache.tenant_resolver', fn () => 0);

        expect(CacheManager::get(CacheManager::TYPE_SUMMARY_DATA, 'test_key'))->toBeNull();
    });

    test('includes tenant ID from Laravel Context', function () {
        // Skip if Context not available (Laravel 10)
        if (! class_exists(Context::class)) {
            $this->markTestSkipped('Laravel Context not available');
        }

        // Set tenant in context
        Context::add('tenant_id', '789');

        // Store value
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'field_type', 'text');

        // Clear context
        Context::flush();

        // Should not find value without tenant
        expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'field_type'))->toBeNull();

        // Restore context
        Context::add('tenant_id', '789');

        // Should find value with tenant
        expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'field_type'))->toBe('text');
    });

    test('works without tenant ID when tenant aware but no tenant set', function () {
        // No resolver, no context - should work without tenant ID
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'no_tenant_key', 'no_tenant_value');

        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'no_tenant_key'))->toBe('no_tenant_value');
    });

    test('custom resolver handles exceptions gracefully', function () {
        // Set up resolver that throws exception
        config()->set('data-lens.cache.tenant_resolver', function () {
            throw new Exception('Tenant detection failed');
        });

        // Should still work without tenant ID
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'error_test', 'value');
        expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'error_test'))->toBe('value');
    });

    test('remember function works with tenant isolation', function () {
        config()->set('data-lens.cache.tenant_resolver', fn () => 'abc');

        $callCount = 0;
        $result = CacheManager::remember(CacheManager::TYPE_MODEL_FIELDS, 'remember_key', function () use (&$callCount) {
            $callCount++;

            return 'remembered_value';
        });

        expect($result)->toBe('remembered_value')
            ->and($callCount)->toBe(1);

        // Second call should use cache
        $result2 = CacheManager::remember(CacheManager::TYPE_MODEL_FIELDS, 'remember_key', function () use (&$callCount) {
            $callCount++;

            return 'different_value';
        });

        expect($result2)->toBe('remembered_value')
            ->and($callCount)->toBe(1);

        // Different tenant should execute callback
        config()->set('data-lens.cache.tenant_resolver', fn () => 'xyz');

        $result3 = CacheManager::remember(CacheManager::TYPE_MODEL_FIELDS, 'remember_key', function () use (&$callCount) {
            $callCount++;

            return 'tenant_xyz_value';
        });

        expect($result3)->toBe('tenant_xyz_value')
            ->and($callCount)->toBe(2);
    });
});
