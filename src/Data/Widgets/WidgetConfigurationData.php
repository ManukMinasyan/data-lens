<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Widgets;

use Padmission\DataLens\Enums\XAxisDateFormat;
use Padmission\DataLens\Enums\XAxisType;
use Padmission\DataLens\Enums\YAxisFormat;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class WidgetConfigurationData extends Data
{
    public function __construct(
        public string $columnSpan = '2',
        public string $height = 'auto',
        public ?string $chartType = null,
        public ?int $refreshInterval = null,
        public bool $showLegend = true,
        public bool $showAxes = true,
        public bool $enableAnimations = true,
        public array $customOptions = [],
        public ?string $xAxisField = null,
        public ?string $xAxisType = 'auto',
        public ?string $yAxisField = null,
        public array $yAxisFields = [],
        public ?string $yAxisType = 'auto',
        public ?string $xAxisLabel = null,
        public ?string $yAxisLabel = null,
        public ?string $yAxisFormat = null,
        public ?string $yAxisCurrency = null,
        public ?int $yAxisDecimals = null,
        public ?string $xAxisDateFormat = null,
        public ?string $xAxisCustomFormat = null,
    ) {}

    public static function defaults(): self
    {
        return new self;
    }

    public function getColumnSpanValue(): string | int
    {
        return match ($this->columnSpan) {
            '1' => 3,     // Quarter width - 3/12 columns
            '2' => 6,     // Half width - 6/12 columns
            '3' => 9,     // Three quarter width - 9/12 columns
            'full' => 12, // Full width - 12/12 columns
            default => (int) $this->columnSpan,
        };
    }

    public function getHeightValue(): ?string
    {
        return match ($this->height) {
            'xs' => '200px',
            'small' => '280px',
            'medium' => '360px',
            'large' => '440px',
            'xl' => '520px',
            'auto', '' => $this->getSmartDefaultHeight(),
            default => null,
        };
    }

    protected function getSmartDefaultHeight(): ?string
    {
        $columnSpanValue = $this->getColumnSpanValue();

        return match (true) {
            $columnSpanValue >= 12 => '360px', // Full width gets medium height
            $columnSpanValue >= 9 => '320px',  // 3/4 width
            $columnSpanValue >= 6 => '300px',  // Half width
            default => null,                    // Quarter width - let it auto size
        };
    }

    public function hasCustomAxisConfiguration(): bool
    {
        return $this->xAxisField !== null || $this->yAxisField !== null || $this->yAxisFields !== [];
    }

    public function getYAxisFields(): array
    {
        if ($this->yAxisFields !== []) {
            return $this->yAxisFields;
        }

        if (! in_array($this->yAxisField, [null, '', '0'], true)) {
            return [$this->yAxisField];
        }

        return [];
    }

    public function getYAxisFormatEnum(): YAxisFormat
    {
        if ($this->yAxisFormat === null) {
            return YAxisFormat::NUMBER;
        }

        return YAxisFormat::tryFrom($this->yAxisFormat) ?? YAxisFormat::NUMBER;
    }

    public function getXAxisDateFormatEnum(): XAxisDateFormat
    {
        if ($this->xAxisDateFormat === null) {
            return XAxisDateFormat::AUTO;
        }

        return XAxisDateFormat::tryFrom($this->xAxisDateFormat) ?? XAxisDateFormat::AUTO;
    }

    public function getCurrencySymbol(): string
    {
        return match ($this->yAxisCurrency) {
            'EUR' => "\u{20AC}",
            'GBP' => "\u{00A3}",
            'JPY' => "\u{00A5}",
            'CNY' => "\u{00A5}",
            'KRW' => "\u{20A9}",
            'INR' => "\u{20B9}",
            'RUB' => "\u{20BD}",
            default => '$',
        };
    }

    public function getYAxisDecimalPlaces(): int
    {
        if ($this->yAxisDecimals !== null) {
            return $this->yAxisDecimals;
        }

        $format = $this->getYAxisFormatEnum();

        return match ($format) {
            YAxisFormat::NUMBER => 0,
            YAxisFormat::NUMBER_THOUSANDS => 0,
            YAxisFormat::NUMBER_MILLIONS => 1,
            YAxisFormat::MONEY_FULL => 2,
            YAxisFormat::MONEY_THOUSANDS => 0,
            YAxisFormat::MONEY_MILLIONS => 1,
            YAxisFormat::PERCENTAGE => 1,
        };
    }

    public function hasAxisFormatting(): bool
    {
        return $this->yAxisFormat !== null || $this->xAxisDateFormat !== null;
    }

    public function getXAxisPhpFormat(): ?string
    {
        $format = $this->getXAxisDateFormatEnum();

        if ($format === XAxisDateFormat::CUSTOM && $this->xAxisCustomFormat !== null) {
            return $this->xAxisCustomFormat;
        }

        return $format->phpFormat();
    }

    public function getXAxisTypeEnum(): XAxisType
    {
        if ($this->xAxisType === null) {
            return XAxisType::AUTO;
        }

        // Handle backward compatibility: 'numeric' was used before, now it's 'linear'
        if ($this->xAxisType === 'numeric') {
            return XAxisType::LINEAR;
        }

        return XAxisType::tryFrom($this->xAxisType) ?? XAxisType::AUTO;
    }
}
