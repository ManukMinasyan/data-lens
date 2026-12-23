<?php

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Relaticle\CustomFields\Models\Concerns\UsesCustomFields;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;

/**
 * Fixture for exercising the real relaticle/custom-fields integration.
 * Only loaded when that package is installed.
 */
class Contact extends Model implements HasCustomFields
{
    use UsesCustomFields;

    protected $table = 'contacts';

    protected $fillable = ['name', 'email', 'phone', 'user_id', 'tenant_id', 'parent_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
