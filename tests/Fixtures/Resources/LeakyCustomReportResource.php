<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Resources;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Resources\CustomReportResource;

class LeakyCustomReportResource extends CustomReportResource
{
    public static function getEloquentQuery(): Builder
    {
        return static::getModel()::query();
    }

    public static function getPages(): array
    {
        return [
            ...parent::getPages(),
            'view' => LeakyViewCustomReport::route('/{record}'),
        ];
    }
}
