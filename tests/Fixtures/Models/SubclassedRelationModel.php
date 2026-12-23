<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Tests\Fixtures\Models\Relations\ActiveUsersHasMany;
use Padmission\DataLens\Tests\Fixtures\Models\Relations\CreatedBy;

class SubclassedRelationModel extends Model
{
    protected $table = 'countries';

    /** @return ActiveUsersHasMany<User, $this> */
    public function users(): ActiveUsersHasMany
    {
        return new ActiveUsersHasMany(User::query(), $this, 'users.country_id', 'id');
    }

    /** @return CreatedBy<User, $this> */
    public function creator(): CreatedBy
    {
        return new CreatedBy(User::query(), $this, 'creator_id', 'id', 'creator');
    }
}
