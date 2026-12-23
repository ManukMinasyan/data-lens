<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum ExportStatus: string
{
    case Queued = 'queued';
    case Exporting = 'exporting';
    case Merging = 'merging';
    case Completed = 'completed';
    case Failed = 'failed';

    public function isActive(): bool
    {
        return in_array($this, self::activeCases(), true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Failed], true);
    }

    /** @return list<self> */
    public static function activeCases(): array
    {
        return [self::Queued, self::Exporting, self::Merging];
    }
}
