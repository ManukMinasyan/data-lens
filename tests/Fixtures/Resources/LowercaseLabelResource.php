<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

/**
 * Mirrors a resource relying on Filament's default model labels, which are
 * all-lowercase (e.g. "property manager").
 */
class LowercaseLabelResource extends Resource
{
    protected static ?string $model = Order::class;

    public static function getModelLabel(): string
    {
        return 'property manager';
    }

    public static function getPluralModelLabel(): string
    {
        return 'property managers';
    }
}
