<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

/**
 * Mirrors a resource whose label carries intentional casing (an acronym) that
 * must be preserved exactly rather than title-cased.
 */
class AcronymLabelResource extends Resource
{
    protected static ?string $model = Order::class;

    public static function getModelLabel(): string
    {
        return 'HOA';
    }

    public static function getPluralModelLabel(): string
    {
        return 'HOAs';
    }
}
