<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostWithReportingAuthor extends Post
{
    protected $table = 'posts';

    public function author(): BelongsTo
    {
        return $this->belongsTo(UserWithReports::class, 'user_id');
    }
}
