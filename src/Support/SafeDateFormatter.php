<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Carbon\Exceptions\InvalidFormatException;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Carbon;
use Padmission\DataLens\Enums\ColumnType;
use TypeError;

class SafeDateFormatter
{
    /**
     * Apply Filament's date / dateTime display flags and override the formatter
     * with a Carbon::parse() call wrapped in try/catch.
     *
     * Why: a custom report column whose saved type is DATE / DATE_TIME but whose
     * actual data is text (e.g. a misconfigured field pointing at customer.name)
     * would otherwise throw InvalidFormatException during render and bring the
     * entire table down. We render the raw scalar instead so the user sees the
     * value that broke parsing.
     */
    public static function apply(
        TextColumn $column,
        ColumnType $type,
        ?string $format = null,
        ?string $timezone = null,
    ): void {
        if (! in_array($type, [ColumnType::DATE, ColumnType::DATE_TIME], true)) {
            return;
        }

        $isDate = $type === ColumnType::DATE;

        $resolvedFormat = $format ?? ($isDate
            ? Utils::getDefaultDateFormat()
            : Utils::getDefaultDateTimeFormat());
        $resolvedTimezone = $timezone ?? Utils::getCurrentTimezone();

        if ($isDate) {
            $column->date($resolvedFormat)->timezone($resolvedTimezone);
        } else {
            $column->dateTime($resolvedFormat)->timezone($resolvedTimezone);
        }

        $column->formatStateUsing(
            static function (mixed $state) use ($resolvedFormat, $resolvedTimezone): ?string {
                if (blank($state)) {
                    return null;
                }

                try {
                    return Carbon::parse($state)
                        ->setTimezone($resolvedTimezone)
                        ->translatedFormat($resolvedFormat);
                } catch (InvalidFormatException | TypeError) {
                    return is_scalar($state) ? (string) $state : null;
                }
            }
        );
    }

    /**
     * Same defensive wrapper as apply(), for Filament's time() formatter.
     */
    public static function applyTime(
        TextColumn $column,
        ?string $format = null,
        ?string $timezone = null,
    ): void {
        $resolvedFormat = $format ?? Utils::getDefaultTimeFormat();
        $resolvedTimezone = $timezone ?? Utils::getCurrentTimezone();

        $column->time($resolvedFormat)->timezone($resolvedTimezone);

        $column->formatStateUsing(
            static function (mixed $state) use ($resolvedFormat, $resolvedTimezone): ?string {
                if (blank($state)) {
                    return null;
                }

                try {
                    return Carbon::parse($state)
                        ->setTimezone($resolvedTimezone)
                        ->translatedFormat($resolvedFormat);
                } catch (InvalidFormatException | TypeError) {
                    return is_scalar($state) ? (string) $state : null;
                }
            }
        );
    }

    /**
     * Same defensive wrapper as apply(), for Filament's since() relative-time formatter.
     */
    public static function applySince(
        TextColumn $column,
        ?string $timezone = null,
    ): void {
        $resolvedTimezone = $timezone ?? Utils::getCurrentTimezone();

        $column->since();

        $column->formatStateUsing(
            static function (mixed $state) use ($resolvedTimezone): ?string {
                if (blank($state)) {
                    return null;
                }

                try {
                    return Carbon::parse($state)
                        ->setTimezone($resolvedTimezone)
                        ->diffForHumans();
                } catch (InvalidFormatException | TypeError) {
                    return is_scalar($state) ? (string) $state : null;
                }
            }
        );
    }
}
