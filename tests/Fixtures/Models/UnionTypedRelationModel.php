<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnionTypedRelationModel extends Model
{
    protected $table = 'posts';

    public function user(): BelongsTo | Builder
    {
        return $this->belongsTo(User::class);
    }
}
