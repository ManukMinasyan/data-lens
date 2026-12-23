<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum ReportContext: string
{
    case API = 'api';
    case EXPORT = 'export';
    case SCHEDULE = 'schedule';
}
