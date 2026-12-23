<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PayableTargetB extends Model
{
    use HasFactory;

    protected $table = 'payable_target_b';

    protected $guarded = [];
}
