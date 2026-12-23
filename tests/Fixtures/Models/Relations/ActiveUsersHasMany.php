<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models\Relations;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @template TRelatedModel of \Illuminate\Database\Eloquent\Model
 * @template TDeclaringModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends HasMany<TRelatedModel, TDeclaringModel>
 */
class ActiveUsersHasMany extends HasMany {}
