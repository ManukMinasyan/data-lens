<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Padmission\DataLens\Concerns\HasDataLensMorphTargets;

class Payable extends Model
{
    use HasDataLensMorphTargets;
    use HasFactory;

    protected $table = 'payables';

    protected $guarded = [];

    public function payeeable(): MorphTo
    {
        return $this->morphTo('payeeable');
    }

    public static function dataLensMorphTargets(): array
    {
        return [
            'payeeable' => [
                PayableTargetA::class,
                PayableTargetB::class,
            ],
        ];
    }
}
