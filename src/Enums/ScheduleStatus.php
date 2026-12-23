<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum ScheduleStatus: string
{
    case ACTIVE = 'active';

    case COMPLETED = 'completed';
    case PAUSED = 'paused';
    case ERROR = 'error';

    /**
     * Get the human-readable label for this status
     */
    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Active',
            self::COMPLETED => 'Completed',
            self::PAUSED => 'Paused',
            self::ERROR => 'Error',
        };
    }

    /**
     * Get the Filament badge color for this status
     */
    public function color(): string
    {
        return match ($this) {
            self::ACTIVE => 'success',
            self::COMPLETED => 'primary',
            self::PAUSED => 'warning',
            self::ERROR => 'danger',
        };
    }

    /**
     * Get all statuses as an associative array for select options
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])
            ->toArray();
    }

    /**
     * Get all viable statuses for user selection (excluding ERROR)
     */
    public static function selectableOptions(): array
    {
        return [
            self::ACTIVE->value => self::ACTIVE->label(),
            self::PAUSED->value => self::PAUSED->label(),
        ];
    }
}
