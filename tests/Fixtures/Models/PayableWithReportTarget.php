<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

class PayableWithReportTarget extends Payable
{
    protected $table = 'payables';

    public static function dataLensMorphTargets(): array
    {
        return [
            'payeeable' => [
                PayableTargetA::class,
                CustomReport::class,
            ],
        ];
    }
}
