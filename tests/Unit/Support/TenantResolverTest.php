<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Support\TenantResolver;

describe('TenantResolver', function () {
    beforeEach(function () {
        // Clear any existing context
        if (class_exists(Context::class)) {
            Context::forget(config('data-lens.tenant_context.key', 'tenant_id'));
        }
    });

    test('returns null when tenancy is disabled', function () {
        // Since we can't easily mock static calls, let's test the behavior
        // by ensuring tenant support is disabled in config
        config()->set('data-lens.tenant_aware', false);

        $result = TenantResolver::getTenantId();

        expect($result)->toBeNull();
    });

    test('handles custom resolver with null value', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', fn () => null);

        $result = TenantResolver::getTenantId();

        expect($result)->toBeNull();
    });

    test('handles custom resolver with empty string', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', fn () => '');

        $result = TenantResolver::getTenantId();

        expect($result)->toBeNull();
    });

    test('handles custom resolver with zero string', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', fn () => '0');

        $result = TenantResolver::getTenantId();

        expect($result)->toBe('0');
    });

    test('handles custom resolver with zero integer', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', fn () => 0);

        $result = TenantResolver::getTenantId();

        expect($result)->toBe('0');
    });

    test('handles custom resolver with regular string', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', fn () => 'abc');

        $result = TenantResolver::getTenantId();

        expect($result)->toBe('abc');
    });

    test('handles laravel context with null value', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', null);

        if (class_exists(Context::class)) {
            Context::add('tenant_id', null);
        }

        $result = TenantResolver::getTenantId();

        expect($result)->toBeNull();
    });

    test('handles laravel context with empty string', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', null);

        if (class_exists(Context::class)) {
            Context::add('tenant_id', '');
        }

        $result = TenantResolver::getTenantId();

        expect($result)->toBeNull();
    });

    test('handles laravel context with zero string', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', null);

        if (class_exists(Context::class)) {
            Context::add('tenant_id', '0');
        }

        $result = TenantResolver::getTenantId();

        expect($result)->toBe('0');
    });

    test('handles laravel context with zero integer', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', null);

        if (class_exists(Context::class)) {
            Context::add('tenant_id', 0);
        }

        $result = TenantResolver::getTenantId();

        expect($result)->toBe('0');
    });

    test('handles laravel context with regular string', function () {
        config()->set('data-lens.tenant_aware', true);
        config()->set('data-lens.cache.tenant_resolver', null);

        if (class_exists(Context::class)) {
            Context::add('tenant_id', 'abc');
        }

        $result = TenantResolver::getTenantId();

        expect($result)->toBe('abc');
    });

    test('handles tryCustomResolver directly with various values', function () {
        $class = new ReflectionClass(TenantResolver::class);
        $method = $class->getMethod('tryCustomResolver');
        $method->setAccessible(true);

        // Test with null resolver
        config()->set('data-lens.cache.tenant_resolver', null);
        $result = $method->invoke(null);
        expect($result)->toBeNull();

        // Test with resolver returning null
        config()->set('data-lens.cache.tenant_resolver', fn () => null);
        $result = $method->invoke(null);
        expect($result)->toBeNull();

        // Test with resolver returning empty string
        config()->set('data-lens.cache.tenant_resolver', fn () => '');
        $result = $method->invoke(null);
        expect($result)->toBeNull();

        // Test with resolver returning '0'
        config()->set('data-lens.cache.tenant_resolver', fn () => '0');
        $result = $method->invoke(null);
        expect($result)->toBe('0');

        // Test with resolver returning 0
        config()->set('data-lens.cache.tenant_resolver', fn () => 0);
        $result = $method->invoke(null);
        expect($result)->toBe('0');

        // Test with resolver returning regular string
        config()->set('data-lens.cache.tenant_resolver', fn () => 'abc');
        $result = $method->invoke(null);
        expect($result)->toBe('abc');
    });

    test('handles tryLaravelContext directly with various values', function () {
        if (! class_exists(Context::class)) {
            skip('Laravel Context not available');
        }

        $class = new ReflectionClass(TenantResolver::class);
        $method = $class->getMethod('tryLaravelContext');
        $method->setAccessible(true);

        // Test with null value
        Context::add('tenant_id', null);
        $result = $method->invoke(null);
        expect($result)->toBeNull();

        // Test with empty string
        Context::add('tenant_id', '');
        $result = $method->invoke(null);
        expect($result)->toBeNull();

        // Test with '0'
        Context::add('tenant_id', '0');
        $result = $method->invoke(null);
        expect($result)->toBe('0');

        // Test with 0
        Context::add('tenant_id', 0);
        $result = $method->invoke(null);
        expect($result)->toBe('0');

        // Test with regular string
        Context::add('tenant_id', 'abc');
        $result = $method->invoke(null);
        expect($result)->toBe('abc');
    });

    test('sets and gets tenant context correctly', function () {
        if (! class_exists(Context::class)) {
            skip('Laravel Context not available');
        }

        config()->set('data-lens.tenant_aware', true);

        // Test setting '0' as tenant ID
        TenantResolver::setTenantContext('0');
        expect(Context::get('tenant_id'))->toBe('0');

        // Test setting 0 as tenant ID
        TenantResolver::setTenantContext(0);
        expect(Context::get('tenant_id'))->toBe('0');

        // Test setting regular string
        TenantResolver::setTenantContext('abc');
        expect(Context::get('tenant_id'))->toBe('abc');

        // Test clearing context
        TenantResolver::clearTenantContext();
        expect(Context::get('tenant_id'))->toBeNull();
    });
});
