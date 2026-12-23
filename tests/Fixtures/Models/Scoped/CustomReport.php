<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models\Scoped;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Models\CustomReport as BaseCustomReport;

class CustomReport extends BaseCustomReport
{
    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $query->where($query->getModel()->qualifyColumn('tenant_id'), Context::get('tenant_id'));
        });
    }
}
