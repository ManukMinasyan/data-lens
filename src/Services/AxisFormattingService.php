<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Carbon\Carbon;
use Exception;
use Padmission\DataLens\Data\Widgets\WidgetConfigurationData;
use Padmission\DataLens\Enums\XAxisDateFormat;

class AxisFormattingService
{
    public function formatXAxisValue(mixed $value, WidgetConfigurationData $config): string
    {
        if ($value === null) {
            return 'N/A';
        }

        $format = $config->getXAxisDateFormatEnum();

        if ($format === XAxisDateFormat::AUTO) {
            return $this->formatXAxisAuto($value);
        }

        $phpFormat = $config->getXAxisPhpFormat();

        if ($phpFormat === null) {
            return (string) $value;
        }

        return $this->formatDate($value, $phpFormat);
    }

    protected function formatXAxisAuto(mixed $value): string
    {
        if ($value instanceof Carbon) {
            return $value->format('M j');
        }

        if (is_string($value) && $this->isDateString($value)) {
            return Carbon::parse($value)->format('M j');
        }

        return (string) $value;
    }

    protected function formatDate(mixed $value, string $phpFormat): string
    {
        try {
            if ($value instanceof Carbon) {
                if ($phpFormat === 'Q Y') {
                    return 'Q' . $value->quarter . ' ' . $value->format('Y');
                }

                return $value->format($phpFormat);
            }

            if (is_string($value)) {
                $carbon = Carbon::parse($value);

                if ($phpFormat === 'Q Y') {
                    return 'Q' . $carbon->quarter . ' ' . $carbon->format('Y');
                }

                return $carbon->format($phpFormat);
            }

            return (string) $value;
        } catch (Exception $e) {
            report($e);

            return $value;
        }
    }

    protected function isDateString(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return true;
        }

        return (bool) preg_match('/^\d{2}\/\d{2}\/\d{4}/', $value);
    }
}
