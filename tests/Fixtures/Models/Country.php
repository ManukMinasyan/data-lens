<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * Test model for demonstrating HasManyThrough and HasOneThrough relationships
 */
class Country extends Model
{
    protected $fillable = ['name', 'code'];

    /**
     * Get all posts for the country through users.
     * This is a HasManyThrough relationship: Country -> User -> Post
     */
    public function posts(): HasManyThrough
    {
        return $this->hasManyThrough(Post::class, User::class);
    }

    /**
     * Get the latest post for the country through users.
     * This is a HasOneThrough relationship: Country -> User -> Post (latest)
     */
    public function latestPost(): HasOneThrough
    {
        return $this->hasOneThrough(Post::class, User::class)
            ->latestOfMany();
    }

    /**
     * Plain HasOneThrough (no ofMany) for calculated-operand coverage.
     */
    public function primaryPost(): HasOneThrough
    {
        return $this->hasOneThrough(Post::class, User::class);
    }

    /**
     * Regular HasMany relationship for comparison
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
