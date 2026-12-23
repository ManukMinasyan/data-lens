<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Widgets;

use Spatie\LaravelData\Data;

class WidgetStylingData extends Data
{
    public function __construct(
        public array $colorMap = [], // Maps aggregation IDs to colors
        public ?string $theme = null,
        public ?int $height = null,
        public bool $showBorder = true,
        public bool $showShadow = true,
        public array $customCss = [],
    ) {}

    public static function defaults(): self
    {
        return new self(
            colorMap: [], // Empty by default - colors will be auto-generated
            theme: 'light',
            showBorder: true,
            showShadow: true,
        );
    }

    public function getColorForAggregation(string $aggregationId): ?string
    {
        return $this->colorMap[$aggregationId] ?? null;
    }

    public function hasCustomColors(): bool
    {
        return $this->colorMap !== [];
    }
}
