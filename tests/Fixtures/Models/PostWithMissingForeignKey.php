<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A post with a belongs-to relationship whose foreign key column isn't on
 * the posts table, like one inherited from a trait shared by other models.
 */
class PostWithMissingForeignKey extends Post
{
    protected $table = 'posts';

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
