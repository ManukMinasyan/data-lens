<?php

declare(strict_types=1);

namespace Padmission\DataLens\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Str;
use Padmission\DataLens\Data\ApiSettingsData;
use Padmission\DataLens\Data\FilterSettingsData;
use Padmission\DataLens\Data\SettingsData;

trait HasApiAccess
{
    /*
    |--------------------------------------------------------------------------
    | API Settings Management
    |--------------------------------------------------------------------------
    */

    public function getApiSettings(): ApiSettingsData
    {
        return $this->settings?->api ?? new ApiSettingsData;
    }

    public function updateApiSettings(ApiSettingsData $apiSettings): void
    {
        $currentSettings = $this->settings ?? new SettingsData(
            filters: new FilterSettingsData,
            api: new ApiSettingsData
        );

        $this->update([
            'settings' => new SettingsData(
                filters: $currentSettings->filters,
                api: $apiSettings
            ),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | API Key Management
    |--------------------------------------------------------------------------
    */

    public function generateApiKey(): string
    {
        $key = Str::random(64);

        $this->updateApiSettings(
            $this->getApiSettings()->additional([
                'api_key' => hash('sha256', $key),
                'api_key_expires_at' => null,
            ])
        );

        return $key;
    }

    public function revokeApiKey(): void
    {
        $this->updateApiSettings(
            $this->getApiSettings()->additional([
                'api_key' => null,
                'api_key_expires_at' => null,
            ])
        );
    }

    public function hasValidApiKey(string $key): bool
    {
        $settings = $this->getApiSettings();

        if (! $settings->hasApiKey()) {
            return false;
        }

        if ($settings->apiKeyExpiresAt && now()->isAfter($settings->apiKeyExpiresAt)) {
            return false;
        }

        return hash_equals($settings->apiKey, hash('sha256', $key));
    }

    /*
    |--------------------------------------------------------------------------
    | UUID Management
    |--------------------------------------------------------------------------
    */

    public function getApiSlug(): string
    {
        return $this->api_uuid ?: (string) $this->getKey();
    }

    public function regenerateApiUuid(): void
    {
        $this->update(['api_uuid' => (string) Str::uuid()]);
    }

    /*
    |--------------------------------------------------------------------------
    | API Accessors
    |--------------------------------------------------------------------------
    */

    public function apiEnabled(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->getApiSettings()->enabled
        );
    }

    public function apiAuthType(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->getApiSettings()->authType->value
        );
    }

    public function apiKey(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->getApiSettings()->apiKey
        );
    }

    public function apiKeyExpiresAt(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->getApiSettings()->apiKeyExpiresAt
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Query Scopes
    |--------------------------------------------------------------------------
    */

    public function scopeApiEnabled($query)
    {
        return $query->where('settings->api->enabled', true);
    }

    public function scopeWithApiKey($query)
    {
        return $query->whereNotNull('settings->api->api_key');
    }
}
