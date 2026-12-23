<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models\Relations;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @template TRelatedModel of \Illuminate\Database\Eloquent\Model
 * @template TDeclaringModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends BelongsTo<TRelatedModel, TDeclaringModel>
 */
class CreatedBy extends BelongsTo {}
