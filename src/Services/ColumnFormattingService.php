<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Support\SafeDateFormatter;
use Padmission\DataLens\Support\Utils;

class ColumnFormattingService
{
    public function applyFormatSettings(Column $column, array $formatSettings, ColumnType $columnType): void
    {
        if ($formatSettings === []) {
            return;
        }

        $this->applyUniversalFormatSettings($column, $formatSettings);
        $this->applyTypeSpecificFormatSettings($column, $formatSettings, $columnType);
    }

    private function applyUniversalFormatSettings(Column $column, array $formatSettings): void
    {
        $this->applyColorAndSizeSettings($column, $formatSettings);
        $this->applyIconSettings($column, $formatSettings);
        $this->applyPrefixSuffixSettings($column, $formatSettings);
        $this->applyCopyableSettings($column, $formatSettings);
    }

    private function applyTypeSpecificFormatSettings(Column $column, array $formatSettings, ColumnType $columnType): void
    {
        $this->applyTextSettings($column, $formatSettings);
        $this->applyNumericSettings($column, $formatSettings);
        $this->applyMoneySettings($column, $formatSettings);
        $this->applyDateSettings($column, $formatSettings, $columnType);
    }

    private function applyColorAndSizeSettings(Column $column, array $formatSettings): void
    {
        if (! empty($formatSettings['color'])) {
            $column->color($formatSettings['color']);
        }

        if (! empty($formatSettings['size'])) {
            $column->size($formatSettings['size']);
        }

        if (! empty($formatSettings['weight'])) {
            $column->weight($formatSettings['weight']);
        }

        if (! empty($formatSettings['family'])) {
            $column->fontFamily($formatSettings['family']);
        }
    }

    private function applyIconSettings(Column $column, array $formatSettings): void
    {
        if (! empty($formatSettings['icon'])) {
            $position = $formatSettings['icon_position'] ?? 'before';
            $iconColor = $formatSettings['icon_color'] ?? null;
            $column->icon($formatSettings['icon'], $position);

            if ($iconColor) {
                $column->iconColor($iconColor);
            }
        }
    }

    private function applyPrefixSuffixSettings(Column $column, array $formatSettings): void
    {
        if (! empty($formatSettings['prefix'])) {
            $column->prefix($formatSettings['prefix']);
        }

        if (! empty($formatSettings['suffix'])) {
            $column->suffix($formatSettings['suffix']);
        }
    }

    private function applyCopyableSettings(Column $column, array $formatSettings): void
    {
        if (isset($formatSettings['copyable']) && $formatSettings['copyable'] === true) {
            $column->copyable();

            if (! empty($formatSettings['copy_message'])) {
                $column->copyMessage($formatSettings['copy_message']);
            }
        }
    }

    private function applyTextSettings(Column $column, array $formatSettings): void
    {
        if (! empty($formatSettings['limit'])) {
            $column->limit((int) $formatSettings['limit']);
        }

        if (! empty($formatSettings['words'])) {
            $column->words((int) $formatSettings['words']);
        }

        if (! empty($formatSettings['line_clamp'])) {
            $column->lineClamp((int) $formatSettings['line_clamp']);
        }

        if (isset($formatSettings['wrap']) && $formatSettings['wrap'] === true) {
            $column->wrap();
        }

        if (
            isset($formatSettings['html'])
            && $formatSettings['html'] === true
            && config('data-lens.features.allow_html_column_format', true)
        ) {
            $column->html();
        }
    }

    private function applyNumericSettings(Column $column, array $formatSettings): void
    {
        $numericOptions = [];

        if (isset($formatSettings['decimal_places'])) {
            $numericOptions['decimalPlaces'] = (int) $formatSettings['decimal_places'];
        }

        if (! empty($formatSettings['locale'])) {
            $numericOptions['locale'] = $formatSettings['locale'];
        }

        if (array_key_exists('thousands_separator', $formatSettings)) {
            $numericOptions['thousandsSeparator'] = $formatSettings['thousands_separator'] ?? '';
        }

        if (array_key_exists('decimal_separator', $formatSettings) && $formatSettings['decimal_separator'] !== '') {
            $numericOptions['decimalSeparator'] = $formatSettings['decimal_separator'];
        }

        // Handle division separately since numeric() doesn't support divideBy
        if (! empty($formatSettings['divide_by'])) {
            $divideBy = (int) $formatSettings['divide_by'];
            if ($divideBy > 0) {
                $column->formatStateUsing(fn ($state): mixed => is_numeric($state) ? $state / $divideBy : $state);
            }
        }

        if ($numericOptions !== []) {
            $column->numeric(...$numericOptions);
        }
    }

    private function applyMoneySettings(Column $column, array $formatSettings): void
    {
        if (! empty($formatSettings['currency'])) {
            // Use Filament's native divideBy parameter instead of formatStateUsing
            // to ensure proper composition with money formatting
            $decimalPlaces = $formatSettings['decimal_places'] ?? null;
            $divideBy = $formatSettings['divide_by'] ?? null;

            $column->money(
                currency: $formatSettings['currency'],
                divideBy: filled($divideBy) ? max(0, (int) $divideBy) : 0,
                locale: $formatSettings['locale'] ?? null,
                decimalPlaces: filled($decimalPlaces) ? (int) $decimalPlaces : null,
            );
        }
    }

    private function applyDateSettings(Column $column, array $formatSettings, ColumnType $columnType): void
    {
        if (! in_array($columnType, [ColumnType::DATE, ColumnType::DATE_TIME], true)) {
            return;
        }

        // Other Column subclasses don't expose date()/dateTime(); skip silently
        // rather than throw mid-render. In practice, every call site in this package
        // constructs TextColumn, so this guard is defensive only.
        if (! $column instanceof TextColumn) {
            return;
        }

        if (! empty($formatSettings['date_format_custom'])) {
            SafeDateFormatter::apply($column, $columnType, $formatSettings['date_format_custom']);
        } elseif (! empty($formatSettings['date_format'])) {
            match ($formatSettings['date_format']) {
                'date' => SafeDateFormatter::apply($column, ColumnType::DATE),
                'datetime' => SafeDateFormatter::apply($column, ColumnType::DATE_TIME),
                'time' => SafeDateFormatter::applyTime($column),
                'since' => SafeDateFormatter::applySince($column),
                default => null,
            };
        }

        if (isset($formatSettings['date_tooltip']) && $formatSettings['date_tooltip'] === true) {
            $column->tooltip(fn ($state) => $state);
        }
    }

    /**
     * Apply default money formatting for aggregate columns.
     * Respects divide_by from column format settings.
     */
    public function applyDefaultMoneyFormatting(Column $column, ?array $columnFormat = null): void
    {
        $currency = Utils::getCurrentCurrency();
        $divideBy = ($columnFormat !== null && ! empty($columnFormat['divide_by']))
            ? max(0, (int) $columnFormat['divide_by'])
            : 0;

        $column->money($currency, $divideBy);
    }

    /**
     * Apply default numeric formatting for aggregate columns.
     * Respects divide_by from column format settings.
     */
    public function applyDefaultNumericFormatting(Column $column, ?array $columnFormat = null): void
    {
        // Handle division first if specified
        if ($columnFormat !== null && ! empty($columnFormat['divide_by'])) {
            $divideBy = (int) $columnFormat['divide_by'];
            if ($divideBy > 0) {
                $column->formatStateUsing(fn ($state): mixed => is_numeric($state) ? $state / $divideBy : $state);
            }
        }

        // Apply numeric formatting
        $column->numeric(
            decimalPlaces: 2,
            decimalSeparator: '.',
            thousandsSeparator: ','
        );
    }
}
