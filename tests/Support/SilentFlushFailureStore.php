<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Support;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\TagSet;

/**
 * Mirrors Upstash (the Redis service behind Laravel Cloud), where
 * `Cache::tags(...)->flush()` returns true but deletes nothing.
 *
 * Laravel's RedisTaggedCache::flush() runs a Lua script opening with
 * `local prefix = table.remove(ARGV, 1)`. Upstash's Lua sandbox makes ARGV a
 * readonly table, so the script aborts before any DEL with
 * "Attempt to modify a readonly table". phpredis returns false for the failed
 * eval and the framework ignores it, so the failure is completely silent.
 * predis throws instead, which $flushThrows reproduces.
 */
class SilentFlushFailureStore extends ArrayStore
{
    public bool $flushThrows = false;

    /** @var array<string, int> */
    public array $calls = ['many' => 0, 'forget' => 0];

    public ?Closure $onForget = null;

    public ?Closure $onPut = null;

    public function tags($names): SilentFlushFailureTaggedCache
    {
        return new SilentFlushFailureTaggedCache(
            $this,
            new TagSet($this, is_array($names) ? $names : func_get_args())
        );
    }

    public function many(array $keys): array
    {
        $this->calls['many']++;

        return parent::many($keys);
    }

    public function put($key, $value, $seconds): bool
    {
        if ($this->onPut instanceof Closure) {
            ($this->onPut)($key);
        }

        return parent::put($key, $value, $seconds);
    }

    public function forget($key): bool
    {
        $this->calls['forget']++;

        if ($this->onForget instanceof Closure) {
            ($this->onForget)($key);
        }

        return parent::forget($key);
    }
}
