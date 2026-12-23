<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Carbon\CarbonInterface;
use Padmission\DataLens\Enums\ApiAuthType;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ApiSettingsData extends Data
{
    public function __construct(
        public bool $enabled = false,
        #[WithCast(EnumCast::class)]
        public ApiAuthType $authType = ApiAuthType::API_KEY,
        public ?string $apiKey = null,
        public ?CarbonInterface $apiKeyExpiresAt = null,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getAuthType(): ApiAuthType
    {
        return $this->authType;
    }

    public function hasApiKey(): bool
    {
        return ! in_array($this->apiKey, [null, '', '0'], true);
    }
}
