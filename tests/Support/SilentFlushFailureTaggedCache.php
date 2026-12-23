<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Support;

use Illuminate\Cache\TaggedCache;
use RuntimeException;

class SilentFlushFailureTaggedCache extends TaggedCache
{
    /**
     * Reports success without deleting anything, exactly as Upstash does with phpredis.
     */
    public function flush(): bool
    {
        if ($this->store instanceof SilentFlushFailureStore && $this->store->flushThrows) {
            throw new RuntimeException('ERR Error running script: @user_script:1: Attempt to modify a readonly table');
        }

        return true;
    }
}
