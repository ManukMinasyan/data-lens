<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

class LabeledModelResource extends Resource
{
    protected static ?string $model = Order::class;

    public static function getModelLabel(): string
    {
        return 'Translated Customer';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Translated Customers';
    }
}
