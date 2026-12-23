<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Throwable;

class CacheManager
{
    public const string TYPE_RELATIONSHIP_CLASS = 'relationship_class';

    public const string TYPE_RELATIONSHIP_TYPE = 'relationship_type';

    public const string TYPE_MODEL_RELATIONSHIPS = 'model_relationships';

    public const string TYPE_MODEL_FIELDS = 'model_fields';

    public const string TYPE_FILTER_TYPE = 'filter_type';

    public const string TYPE_THROUGH_RELATIONSHIP_METADATA = 'through_relationship_metadata';

    public const string TYPE_MODEL_THROUGH_RELATIONSHIPS = 'model_through_relationships';

    public const string TYPE_SUMMARY_DATA = 'summary_data';

    public const string TYPE_REPORT_DATA = 'report_data';

    public const string TYPE_CUSTOM_FIELD_OPTIONS = 'custom_field_options';

    public const array CACHE_TYPES = [
        self::TYPE_RELATIONSHIP_CLASS,
        self::TYPE_RELATIONSHIP_TYPE,
        self::TYPE_MODEL_RELATIONSHIPS,
        self::TYPE_MODEL_FIELDS,
        self::TYPE_FILTER_TYPE,
        self::TYPE_THROUGH_RELATIONSHIP_METADATA,
        self::TYPE_MODEL_THROUGH_RELATIONSHIPS,
        self::TYPE_SUMMARY_DATA,
        self::TYPE_REPORT_DATA,
        self::TYPE_CUSTOM_FIELD_OPTIONS,
    ];

    public const string KEY_VERSION = 'v2';

    private const int DEFAULT_TTL_SECONDS = 21600;

    private const int REGISTRY_MIN_TTL_SECONDS = 604800;

    private const string TENANT_PREFIX = 'tenant_';

    private const string REGISTRY_KEY = 'cache_keys_registry';

    private const string TAGGED_ENTRY_REGISTRY_KEY = 'tagged_entries_registry';

    public static function isEnabled(): bool
    {
        if (app()->environment('local') && ! config('data-lens.cache.force_in_local', false)) {
            return false;
        }

        return config('data-lens.cache.enabled', true);
    }

    public static function isSummaryDataCacheEnabled(): bool
    {
        return self::isEnabled() && (bool) config('data-lens.cache.summary_data_enabled', true);
    }

    public static function get(string $type, string $key): mixed
    {
        if (! self::isEnabled()) {
            return null;
        }

        self::validateType($type);

        return self::createStore($type)->get(self::buildKey($type, $key));
    }

    public static function getWithReportTags(string $type, string $key, int $reportId, ?int $summaryId = null): mixed
    {
        if (! self::isEnabled()) {
            return null;
        }

        self::validateType($type);
        $fullKey = self::buildKey($type, $key);

        $store = Cache::store();

        if ($store->supportsTags()) {
            return $store->tags(self::buildReportTags($type, $reportId, $summaryId))->get($fullKey);
        }

        return $store->get($fullKey);
    }

    public static function put(string $type, string $key, mixed $value): void
    {
        if (! self::isEnabled()) {
            return;
        }

        self::validateType($type);
        $fullKey = self::buildKey($type, $key);

        self::createStore($type)->put(
            $fullKey,
            $value,
            now()->addSeconds(self::getTtl($type))
        );

        // Registered after the write: a clear running in between then can't leave this
        // entry stored but unregistered.
        self::trackCacheKey($type, $fullKey);
    }

    public static function remember(string $type, string $key, callable $callback): mixed
    {
        if (! self::isEnabled()) {
            return $callback();
        }

        self::validateType($type);
        $fullKey = self::buildKey($type, $key);

        $value = self::createStore($type)->remember(
            $fullKey,
            now()->addSeconds(self::getTtl($type)),
            $callback
        );

        self::trackCacheKey($type, $fullKey);

        return $value;
    }

    /**
     * Store data with custom TTL (Time To Live)
     */
    public static function putWithCustomTtl(string $type, string $key, mixed $value, int $customTtlSeconds): void
    {
        if (! self::isEnabled()) {
            return;
        }

        self::validateType($type);
        $fullKey = self::buildKey($type, $key);

        self::createStore($type)->put(
            $fullKey,
            $value,
            now()->addSeconds($customTtlSeconds)
        );

        // Registered after the write: a clear running in between then can't leave this
        // entry stored but unregistered.
        self::trackCacheKey($type, $fullKey);
    }

    /**
     * Remember data with custom TTL
     */
    public static function rememberWithCustomTtl(string $type, string $key, callable $callback, int $customTtlSeconds): mixed
    {
        if (! self::isEnabled()) {
            return $callback();
        }

        self::validateType($type);
        $fullKey = self::buildKey($type, $key);

        $value = self::createStore($type)->remember(
            $fullKey,
            now()->addSeconds($customTtlSeconds),
            $callback
        );

        self::trackCacheKey($type, $fullKey);

        return $value;
    }

    /**
     * Store report-tagged data with custom TTL
     */
    public static function putWithReportTagsAndCustomTtl(
        string $type,
        string $key,
        mixed $value,
        int $reportId,
        int $customTtlSeconds,
        ?int $summaryId = null
    ): void {
        if (! self::isEnabled()) {
            return;
        }

        self::validateType($type);
        $fullKey = self::buildKey($type, $key);

        $store = Cache::store();

        if ($store->supportsTags()) {
            $tags = self::buildReportTags($type, $reportId, $summaryId);

            $store->tags($tags)->put(
                $fullKey,
                $value,
                now()->addSeconds($customTtlSeconds)
            );

            self::trackTaggedEntry($fullKey, $tags, $reportId, $summaryId, $customTtlSeconds);
        } else {
            $store->put($fullKey, $value, now()->addSeconds($customTtlSeconds));
            self::trackCacheKey($type, $fullKey);
        }
    }

    public static function clear(?string $type = null): void
    {
        if ($type === null) {
            foreach (self::CACHE_TYPES as $cacheType) {
                self::clearType($cacheType);
            }

            return;
        }

        self::validateType($type);
        self::clearType($type);
    }

    /**
     * Clear all cache data related to a specific report
     */
    public static function clearReportCache(int $reportId): void
    {
        self::clearReportCaches([$reportId], []);
    }

    /**
     * Clear cache data for a specific summary
     */
    public static function clearSummaryCache(int $summaryId): void
    {
        self::clearReportCaches([], [$summaryId]);
    }

    /**
     * Clear report and summary caches for many ids in a single tagged flush.
     *
     * @param  array<int, int>  $reportIds
     * @param  array<int, int>  $summaryIds
     */
    public static function clearReportCaches(array $reportIds, array $summaryIds): void
    {
        if (! self::isEnabled()) {
            return;
        }

        if ($reportIds === [] && $summaryIds === []) {
            return;
        }

        $store = Cache::store();

        if (! $store->supportsTags()) {
            // Non-tagged keys carry no report id (SummaryDataService writes
            // `summary_<id>_data`), so report-level clearing needs the summary ids too.
            $patterns = [];

            foreach ($reportIds as $reportId) {
                $patterns[] = self::buildKeyPattern(self::TYPE_REPORT_DATA, 'report_' . $reportId . '_*');
                $patterns[] = self::buildKeyPattern(self::TYPE_SUMMARY_DATA, 'summary_*_report_' . $reportId . '_*');
            }

            foreach ($summaryIds as $summaryId) {
                $patterns[] = self::buildKeyPattern(self::TYPE_SUMMARY_DATA, 'summary_' . $summaryId . '_*');
            }

            self::clearByPatterns($patterns);

            return;
        }

        $tags = [];
        $registryKeys = [];

        foreach ($reportIds as $reportId) {
            $tags[] = self::getPrefix() . ':report_' . $reportId;
            $registryKeys[] = self::taggedEntryRegistryKey('report', $reportId);
        }

        foreach ($summaryIds as $summaryId) {
            $tags[] = self::getPrefix() . ':summary_' . $summaryId;
            $registryKeys[] = self::taggedEntryRegistryKey('summary', $summaryId);
        }

        foreach ($store->many($registryKeys) as $registryKey => $entries) {
            if (is_array($entries) && $entries !== []) {
                self::forgetTaggedEntries($registryKey);
            }
        }

        // predis throws where phpredis returns false for the failed Lua flush. The registry
        // pass above has already cleared what it tracks, so a host's save must not fail here.
        try {
            $store->tags($tags)->flush();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Add cache tags for report-specific data
     */
    public static function putWithReportTags(string $type, string $key, mixed $value, int $reportId, ?int $summaryId = null): void
    {
        if (! self::isEnabled()) {
            return;
        }

        self::validateType($type);
        $fullKey = self::buildKey($type, $key);

        $store = Cache::store();

        if ($store->supportsTags()) {
            $tags = self::buildTags($type);
            $tags[] = self::getPrefix() . ':report_' . $reportId;

            if ($summaryId !== null && $summaryId !== 0) {
                $tags[] = self::getPrefix() . ':summary_' . $summaryId;
            }

            $store->tags($tags)->put(
                $fullKey,
                $value,
                now()->addSeconds(self::getTtl($type))
            );

            self::trackTaggedEntry($fullKey, $tags, $reportId, $summaryId, self::getTtl($type));
        } else {
            // Fallback tracking for non-tagged stores
            $store->put($fullKey, $value, now()->addSeconds(self::getTtl($type)));
            self::trackCacheKey($type, $fullKey);
        }
    }

    private static function clearType(string $type): void
    {
        $store = Cache::store();

        if ($store->supportsTags()) {
            self::clearUsingTags($store, $type);
        } else {
            self::clearUsingRegistry($store, $type);
        }
    }

    private static function createStore(string $type): Repository
    {
        $store = Cache::store();

        if ($store->supportsTags()) {
            return $store->tags(self::buildTags($type));
        }

        return $store;
    }

    private static function buildKey(string $type, string $key): string
    {
        $segments = [self::getPrefix(), self::KEY_VERSION, $type];

        if (Utils::isTenantEnabled() && ($tenantId = TenantResolver::getTenantId()) !== null) {
            $segments[] = self::TENANT_PREFIX . $tenantId;
        }

        $segments[] = $key;

        return implode(':', $segments);
    }

    /**
     * A fnmatch pattern matching the keys buildKey() produces for this type.
     *
     * Must mirror buildKey()'s segments (prefix, version, type, optional tenant),
     * or the pattern never matches a real cache key.
     */
    private static function buildKeyPattern(string $type, string $keyPattern): string
    {
        // The wildcard absorbs buildKey()'s optional tenant segment: fnmatch's `*`
        // matches `:` and the empty string, so one pattern covers both a
        // tenant-scoped key and a key written with no tenant in context.
        return self::getPrefix() . ':' . self::KEY_VERSION . ':' . $type . ':*' . $keyPattern;
    }

    private static function getTag(string $type): string
    {
        return sprintf('%s:%s', self::getPrefix(), $type);
    }

    private static function getTenantTag(string $tenantId): string
    {
        return self::getPrefix() . ':' . self::TENANT_PREFIX . $tenantId;
    }

    private static function getTenantScopedTypeTag(string $type, string $tenantId): string
    {
        return sprintf('%s:%s%s:%s', self::getPrefix(), self::TENANT_PREFIX, $tenantId, $type);
    }

    private static function getPrefix(): string
    {
        return config('data-lens.cache.prefix', 'data_lens');
    }

    private static function getTtl(string $type): int
    {
        return (int) config("data-lens.cache.ttl.{$type}", self::DEFAULT_TTL_SECONDS);
    }

    private static function clearUsingTags(Repository $store, string $type): void
    {
        if (Utils::isTenantEnabled() && ($tenantId = TenantResolver::getTenantId()) !== null) {
            $store->tags([self::getTenantScopedTypeTag($type, $tenantId)])->flush();

            return;
        }

        $store->tags([self::getTag($type)])->flush();
    }

    private static function clearUsingRegistry(Repository $store, string $type): void
    {
        $registryKey = self::getRegistryKey($type);
        $keys = $store->get($registryKey, []);

        foreach ($keys as $key) {
            $store->forget($key);
        }

        $store->forget($registryKey);

        // When clearing globally without an active tenant (e.g. CLI or global
        // schema change), also clear every tenant's registry for this type.
        if (! Utils::isTenantEnabled() || TenantResolver::getTenantId() === null) {
            $tenantRegistryIndexKey = self::getTenantRegistryIndexKey($type);
            $tenantRegistryKeys = $store->get($tenantRegistryIndexKey, []);

            foreach ($tenantRegistryKeys as $tenantRegistryKey) {
                $tenantKeys = $store->get($tenantRegistryKey, []);
                foreach ($tenantKeys as $tenantKey) {
                    $store->forget($tenantKey);
                }
                $store->forget($tenantRegistryKey);
            }

            $store->forget($tenantRegistryIndexKey);
        }
    }

    private static function trackCacheKey(string $type, string $key): void
    {
        $store = Cache::store();

        if ($store->supportsTags()) {
            return;
        }

        $registryKey = self::getRegistryKey($type);

        // Most writes refresh a key that is already registered: check without the lock first,
        // so they don't queue on it. Safe because callers register after writing: a clear that
        // removes the key also removes the entry.
        if (! in_array($key, $store->get($registryKey, []), true)) {
            // Read-modify-write under the same lock clearByPatterns() takes, so a concurrent
            // clear or track can't drop this registration.
            self::withRegistryLock($registryKey, function () use ($store, $registryKey, $key): void {
                $keys = $store->get($registryKey, []);

                if (! in_array($key, $keys, true)) {
                    $keys[] = $key;
                    $store->put($registryKey, $keys, now()->addDays(7));
                }
            });
        }

        if (Utils::isTenantEnabled() && TenantResolver::getTenantId() !== null) {
            $indexKey = self::getTenantRegistryIndexKey($type);

            if (in_array($registryKey, $store->get($indexKey, []), true)) {
                return;
            }

            self::withRegistryLock($indexKey, function () use ($store, $indexKey, $registryKey): void {
                $indexed = $store->get($indexKey, []);
                if (! in_array($registryKey, $indexed, true)) {
                    $indexed[] = $registryKey;
                    $store->put($indexKey, $indexed, now()->addDays(7));
                }
            });
        }
    }

    private static function getTenantRegistryIndexKey(string $type): string
    {
        return implode(':', [self::getPrefix(), self::REGISTRY_KEY, $type, 'tenant_registries']);
    }

    private static function getRegistryKey(string $type): string
    {
        $segments = [self::getPrefix(), self::REGISTRY_KEY, $type];

        // Report data is invalidated through a cached_at flag every tenant shares, so a
        // write from any tenant (or none) must reach every tenant's entries.
        if (in_array($type, [self::TYPE_SUMMARY_DATA, self::TYPE_REPORT_DATA], true)) {
            return implode(':', $segments);
        }

        if (Utils::isTenantEnabled() && ($tenantId = TenantResolver::getTenantId()) !== null) {
            $segments[] = self::TENANT_PREFIX . $tenantId;
        }

        return implode(':', $segments);
    }

    /**
     * Record a tagged entry so it can be removed without relying on tag flushing.
     *
     * `Cache::tags(...)->flush()` is not dependable everywhere: on Upstash (the Redis
     * service behind Laravel Cloud) the framework's flush runs a Lua script that opens
     * with `table.remove(ARGV, 1)`, Upstash's sandbox rejects the mutation as a readonly
     * table, and the driver reports success while deleting nothing. Report caches then
     * survive until TTL. Tag flushing stays as the fast path; this registry is what makes
     * clearing correct regardless of the store.
     *
     * @param  array<int, string>  $tags
     */
    private static function trackTaggedEntry(string $fullKey, array $tags, int $reportId, ?int $summaryId = null, int $ttlSeconds = self::REGISTRY_MIN_TTL_SECONDS): void
    {
        self::appendTaggedEntry(self::taggedEntryRegistryKey('report', $reportId), $fullKey, $tags, $ttlSeconds);

        if ($summaryId !== null && $summaryId !== 0) {
            self::appendTaggedEntry(self::taggedEntryRegistryKey('summary', $summaryId), $fullKey, $tags, $ttlSeconds);
        }
    }

    /**
     * @param  array<int, string>  $tags
     */
    private static function appendTaggedEntry(string $registryKey, string $fullKey, array $tags, int $ttlSeconds): void
    {
        $write = function () use ($registryKey, $fullKey, $tags, $ttlSeconds): void {
            $store = Cache::store();

            // Shape is deliberately loose: the registry outlives deploys, so entries written
            // by an older version may not match the current shape.
            /** @var array<int, array<string, mixed>> $entries */
            $entries = $store->get($registryKey, []);
            $now = now()->getTimestamp();
            $entryExpiresAt = $now + max(self::REGISTRY_MIN_TTL_SECONDS, $ttlSeconds);

            $nonce = bin2hex(random_bytes(8));
            $found = false;

            foreach ($entries as $index => $entry) {
                if (($entry['key'] ?? null) === $fullKey) {
                    $entries[$index]['tags'] = array_values($tags);
                    $entries[$index]['expires_at'] = $entryExpiresAt;
                    $entries[$index]['nonce'] = $nonce;
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                $entries[] = [
                    'key' => $fullKey,
                    'tags' => array_values($tags),
                    'expires_at' => $entryExpiresAt,
                    'nonce' => $nonce,
                ];
            }

            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => (int) ($entry['expires_at'] ?? $entryExpiresAt) > $now
            ));

            $latestExpiresAt = max(array_map(
                fn (array $entry): int => (int) ($entry['expires_at'] ?? $entryExpiresAt),
                $entries
            ) ?: [$entryExpiresAt]);

            // Written untagged on purpose: a working tag flush must not wipe the registry
            // that the non-working case depends on.
            $store->put($registryKey, $entries, $latestExpiresAt - $now);
        };

        self::withRegistryLock($registryKey, $write);
    }

    private static function forgetTaggedEntries(string $registryKey): void
    {
        self::withRegistryLock($registryKey, function () use ($registryKey): void {
            $store = Cache::store();

            /** @var array<int, array<string, mixed>> $entries */
            $entries = $store->get($registryKey, []);

            foreach ($entries as $entry) {
                $key = $entry['key'] ?? null;
                $tags = $entry['tags'] ?? [];

                if (! is_string($key) || ! is_array($tags) || $tags === []) {
                    continue;
                }

                /** @var array<int, string> $tags */

                // forget() resolves the same tag namespace put() wrote under and issues a
                // plain DEL, so it works where the Lua-based flush does not.
                $store->tags($tags)->forget($key);
            }

            // Re-read rather than delete: an append that could not get the lock may have
            // added an entry this pass never forgot.
            /** @var array<int, array<string, mixed>> $current */
            $current = $store->get($registryKey, []);
            $remaining = array_values(array_filter(
                $current,
                fn (mixed $entry): bool => ! in_array($entry, $entries, true)
            ));

            $remaining === []
                ? $store->forget($registryKey)
                : self::putTaggedRegistry($registryKey, $remaining);
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private static function putTaggedRegistry(string $registryKey, array $entries): void
    {
        $now = now()->getTimestamp();
        $latestExpiresAt = max(array_map(
            fn (array $entry): int => (int) ($entry['expires_at'] ?? $now + self::REGISTRY_MIN_TTL_SECONDS),
            $entries
        ));

        // Written untagged on purpose: a working tag flush must not wipe the registry
        // that the non-working case depends on.
        Cache::store()->put($registryKey, $entries, max(1, $latestExpiresAt - $now));
    }

    /**
     * Runs $callback once, holding the registry lock when the store can provide it.
     */
    private static function withRegistryLock(string $registryKey, Closure $callback): void
    {
        $store = Cache::store()->getStore();
        $lock = $store instanceof LockProvider
            ? $store->lock('data_lens:registry:' . hash('sha256', $registryKey), 10)
            : null;

        try {
            $acquired = $lock?->block(1) === true;
        } catch (Throwable) {
            $acquired = false;
        }

        try {
            $callback();
        } finally {
            if ($acquired) {
                $lock->release();
            }
        }
    }

    private static function taggedEntryRegistryKey(string $scope, int $id): string
    {
        // Report tags are not tenant-scoped (`prefix:report_{id}`). The registry
        // must match that, otherwise a silent tagged-flush failure only forgets
        // the current tenant's entries and leaves other tenants stale.
        return implode(':', [self::getPrefix(), self::TAGGED_ENTRY_REGISTRY_KEY, $scope, (string) $id]);
    }

    /**
     * Forget every tracked key matching a pattern, for stores without tag support.
     *
     * Scans the same typed registries that trackCacheKey() writes. An earlier
     * implementation read a `pattern_registry` key that nothing ever populated,
     * so this silently forgot nothing on file and database stores. Only the report
     * and summary registries can hold keys these patterns match.
     *
     * @param  array<int, string>  $patterns
     */
    private static function clearByPatterns(array $patterns): void
    {
        $store = Cache::store();

        $registryKeys = [
            self::getRegistryKey(self::TYPE_SUMMARY_DATA),
            self::getRegistryKey(self::TYPE_REPORT_DATA),
        ];

        foreach ($registryKeys as $registryKey) {
            // Re-read inside the lock: rewriting an earlier snapshot would drop a key that
            // another request registered in between.
            self::withRegistryLock($registryKey, function () use ($store, $registryKey, $patterns): void {
                $trackedKeys = $store->get($registryKey);

                if (! is_array($trackedKeys) || $trackedKeys === []) {
                    return;
                }

                $remaining = [];

                foreach ($trackedKeys as $key) {
                    if (self::matchesAnyPattern($key, $patterns)) {
                        $store->forget($key);

                        continue;
                    }

                    $remaining[] = $key;
                }

                if (count($remaining) === count($trackedKeys)) {
                    return;
                }

                $remaining === []
                    ? $store->forget($registryKey)
                    : $store->put($registryKey, $remaining, now()->addDays(7));
            });
        }
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private static function matchesAnyPattern(string $key, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $key)) {
                return true;
            }
        }

        return false;
    }

    private static function buildTags(string $type): array
    {
        if (Utils::isTenantEnabled() && ($tenantId = TenantResolver::getTenantId()) !== null) {
            // Include BOTH the shared type tag (so global/CLI clears flush all tenants)
            // and the tenant-scoped type tag (so one tenant's clear never flushes another).
            return [
                self::getTag($type),
                self::getTenantScopedTypeTag($type, $tenantId),
                self::getTenantTag($tenantId),
            ];
        }

        return [self::getTag($type)];
    }

    private static function buildReportTags(string $type, int $reportId, ?int $summaryId = null): array
    {
        $tags = [self::getPrefix() . ':report_' . $reportId];

        if ($summaryId !== null && $summaryId !== 0) {
            $tags[] = self::getPrefix() . ':summary_' . $summaryId;
        }

        if (Utils::isTenantEnabled() && ($tenantId = TenantResolver::getTenantId()) !== null) {
            $tags[] = self::getTenantScopedTypeTag($type, $tenantId);
            $tags[] = self::getTenantTag($tenantId);
        }

        return $tags;
    }

    private static function validateType(string $type): void
    {
        if (! in_array($type, self::CACHE_TYPES, true)) {
            throw new InvalidArgumentException(
                __('data-lens::data-lens.service_errors.invalid_cache_type', ['type' => $type, 'types' => implode(', ', self::CACHE_TYPES)])
            );
        }
    }
}
