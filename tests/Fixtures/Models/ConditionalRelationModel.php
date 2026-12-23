<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fixture exercising a relation-typed method that conditionally returns null
 * (a query helper masquerading as a relationship), which previously crashed
 * RelationFinder with "Call to a member function getRelated() on null".
 */
class ConditionalRelationModel extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inactiveOwner(): ?BelongsTo
    {
        return null;
    }
}
