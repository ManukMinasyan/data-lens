<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Relaticle\CustomFields\Models\Concerns\UsesCustomFields;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;

class PayableTargetA extends Model implements HasCustomFields
{
    use HasFactory;
    use UsesCustomFields;

    protected $table = 'payable_target_a';

    protected $guarded = [];
}
