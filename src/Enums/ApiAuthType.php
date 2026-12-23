<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum ApiAuthType: string
{
    case NONE = 'none';
    case API_KEY = 'api_key';
    case SANCTUM = 'sanctum';
}
