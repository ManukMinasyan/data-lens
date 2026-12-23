<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Observers\CustomFieldCacheInvalidationObserver;
use Padmission\DataLens\Services\CacheManager;

beforeEach(function () {
    Cache::flush();
    config()->set('data-lens.cache.enabled', true);
    config()->set('data-lens.cache.force_in_local', true);
});

afterEach(function () {
    Context::flush();
    config()->set('data-lens.tenant_aware', false);
    config()->set('data-lens.cache.enabled', true);
    config()->set('data-lens.cache.force_in_local', false);
});

test('created event clears model fields cache', function () {
    CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'test_key', 'test_value');

    expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test_key'))->toBe('test_value');

    $observer = new CustomFieldCacheInvalidationObserver;
    $observer->created(Mockery::mock(Model::class));

    expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'test_key'))->toBeNull();
});

test('created event clears custom field options cache', function () {
    CacheManager::put(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS, 'options_key', 'options_value');

    expect(CacheManager::get(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS, 'options_key'))->toBe('options_value');

    $observer = new CustomFieldCacheInvalidationObserver;
    $observer->created(Mockery::mock(Model::class));

    expect(CacheManager::get(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS, 'options_key'))->toBeNull();
});

test('updated event clears model fields and custom field options caches', function () {
    CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'fields_key', 'fields_value');
    CacheManager::put(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS, 'options_key', 'options_value');

    $observer = new CustomFieldCacheInvalidationObserver;
    $observer->updated(Mockery::mock(Model::class));

    expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'fields_key'))->toBeNull();
    expect(CacheManager::get(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS, 'options_key'))->toBeNull();
});

test('deleted event clears model fields and custom field options caches', function () {
    CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'fields_key', 'fields_value');
    CacheManager::put(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS, 'options_key', 'options_value');

    $observer = new CustomFieldCacheInvalidationObserver;
    $observer->deleted(Mockery::mock(Model::class));

    expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'fields_key'))->toBeNull();
    expect(CacheManager::get(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS, 'options_key'))->toBeNull();
});

test('cache invalidation clears filter types but not unrelated cache types on non-tagging stores', function () {
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', storage_path('framework/testing/cache'));

    CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, 'fields_key', 'fields_value');
    CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'filter_key', 'filter_value');
    CacheManager::put(CacheManager::TYPE_MODEL_RELATIONSHIPS, 'rel_key', 'rel_value');

    $observer = new CustomFieldCacheInvalidationObserver;
    $observer->created(Mockery::mock(Model::class));

    expect(CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, 'fields_key'))->toBeNull();
    expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'filter_key'))->toBeNull();
    expect(CacheManager::get(CacheManager::TYPE_MODEL_RELATIONSHIPS, 'rel_key'))->toBe('rel_value');
});

test('a tenant custom field change clears that tenant filter types on tagging stores', function () {
    config()->set('cache.default', 'array');
    config()->set('data-lens.tenant_aware', true);
    Context::add('tenant_id', '1');

    CacheManager::put(CacheManager::TYPE_FILTER_TYPE, 'Order.custom_fields::priority', 'text');

    (new CustomFieldCacheInvalidationObserver)->updated(Mockery::mock(Model::class));

    expect(CacheManager::get(CacheManager::TYPE_FILTER_TYPE, 'Order.custom_fields::priority'))->toBeNull();
});

test('registerForCustomFieldModels skips when custom fields integration is disabled', function () {
    config()->set('data-lens.integrations.custom_fields', false);

    CustomFieldCacheInvalidationObserver::registerForCustomFieldModels();

    expect(true)->toBeTrue();
});

test('registerForCustomFieldModels skips when CustomFields class does not exist', function () {
    config()->set('data-lens.integrations.custom_fields', true);

    CustomFieldCacheInvalidationObserver::registerForCustomFieldModels();

    expect(true)->toBeTrue();
});
