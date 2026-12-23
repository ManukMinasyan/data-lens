<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum ScheduleHistoryStatus: string
{
    case PENDING = 'pending';
    case PROCESSING = 'processing';
    case GENERATED = 'generated';
    case SENDING = 'sending';
    case SUCCESS = 'success';
    case FAILED = 'failed';
}
