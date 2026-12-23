<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\Components;

use Carbon\CarbonInterface;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\Utils;

class ApiAccessComponent
{
    private const string API_KEY_MASK = '••••••••••••••••••••••••';

    public static function getSchema(): array
    {
        return [
            ...self::getToggleSchema(),
            ...self::getAuthOptionsSchema(),
            ...self::getSecurityManagementSchema(),
            ...self::getEndpointsSchema(),
            ...self::getUsageExamplesSchema(),
            ...self::getPlaceholdersSchema(),
        ];
    }

    private static function getToggleSchema(): array
    {
        return [
            Toggle::make('settings.api.enabled')
                ->label(__('data-lens::data-lens.api.enable_api'))
                ->helperText(__('data-lens::data-lens.api.enable_api_help'))
                ->reactive()
                ->afterStateUpdated(function ($state, callable $set, $record): void {
                    if ($state && $record && $record->exists && ! $record->api_uuid) {
                        $record->update(['api_uuid' => (string) Str::uuid()]);
                    }
                }),
        ];
    }

    private static function getAuthOptionsSchema(): array
    {
        return [
            Select::make('settings.api.auth_type')
                ->label(__('data-lens::data-lens.api.authentication'))
                ->options([
                    ApiAuthType::NONE->value => __('data-lens::data-lens.api.no_auth'),
                    ApiAuthType::API_KEY->value => __('data-lens::data-lens.api.api_key'),
                    ApiAuthType::SANCTUM->value => __('data-lens::data-lens.api.sanctum_token'),
                ])
                ->default(ApiAuthType::SANCTUM->value)
                ->required()
                ->visible(fn ($get) => $get('settings.api.enabled'))
                ->reactive()
                ->helperText(fn ($state): string => match ($state) {
                    ApiAuthType::NONE->value => __('data-lens::data-lens.api.public_access_warning'),
                    ApiAuthType::API_KEY->value => __('data-lens::data-lens.api.api_key_required'),
                    ApiAuthType::SANCTUM->value => __('data-lens::data-lens.api.bearer_token_required'),
                    default => ''
                }),

            TextInput::make('api_key_display')
                ->label(__('data-lens::data-lens.api.api_key'))
                ->disabled()
                ->placeholder(__('data-lens::data-lens.api.no_api_key_generated'))
                ->visible(fn ($get): bool => $get('settings.api.auth_type') === ApiAuthType::API_KEY->value && $get('settings.api.enabled'))
                ->dehydrated(false)
                ->formatStateUsing(function ($state, $record) {
                    if (! $record || ! $record->getApiSettings()->hasApiKey()) {
                        return;
                    }

                    return self::API_KEY_MASK;
                }),
        ];
    }

    /**
     * Never allow client form submissions to expose or overwrite the stored API
     * key hash; preserve the persisted hash and expiry server-side on save.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function preserveExistingApiKey(array $data, ?Model $record): array
    {
        if (! isset($data['settings']) || ! is_array($data['settings'])) {
            return $data;
        }

        if (! isset($data['settings']['api']) || ! is_array($data['settings']['api'])) {
            return $data;
        }

        unset($data['settings']['api']['api_key'], $data['settings']['api']['api_key_expires_at']);

        if ($record instanceof CustomReport) {
            $existing = $record->getApiSettings();

            if ($existing->apiKey !== null) {
                $data['settings']['api']['api_key'] = $existing->apiKey;
            }

            if ($existing->apiKeyExpiresAt instanceof CarbonInterface) {
                $data['settings']['api']['api_key_expires_at'] = $existing->apiKeyExpiresAt;
            }
        }

        return $data;
    }

    private static function getEndpointsSchema(): array
    {
        return [
            Section::make(__('data-lens::data-lens.api.api_endpoints'))
                ->visible(fn ($get, $record): bool => $get('settings.api.enabled') && $record && $record->exists && $record->api_uuid)
                ->schema([
                    TextInput::make('endpoint_info')
                        ->label(__('data-lens::data-lens.api.report_info'))
                        ->disabled()
                        ->dehydrated(false)
                        ->formatStateUsing(fn ($record): string => $record && $record->api_uuid ? self::getReportInfoUrl($record->api_uuid) : ''),

                    TextInput::make('endpoint_data')
                        ->label(__('data-lens::data-lens.api.report_data'))
                        ->disabled()
                        ->dehydrated(false)
                        ->formatStateUsing(fn ($record): string => $record && $record->api_uuid ? self::getReportDataUrl($record->api_uuid) : ''),
                ])
                ->columns(1),
        ];
    }

    private static function getUsageExamplesSchema(): array
    {
        return [
            Section::make(__('data-lens::data-lens.api.usage_example'))
                ->visible(fn ($get, $record): bool => $get('settings.api.enabled') && $record && $record->exists && $record->api_uuid)
                ->schema([
                    Textarea::make('curl_example')
                        ->label(__('data-lens::data-lens.api.curl_command'))
                        ->disabled()
                        ->dehydrated(false)
                        ->formatStateUsing(fn ($record, $get): string => $record && $record->api_uuid
                            ? self::getCurlExample($record->api_uuid, $get('settings.api.auth_type'))
                            : '')
                        ->rows(2),
                ])
                ->columns(1),
        ];
    }

    private static function getSecurityManagementSchema(): array
    {
        return [
            Actions::make([
                Action::make('generate_api_key')
                    ->label(__('data-lens::data-lens.api.generate_api_key'))
                    ->icon('heroicon-o-key')
                    ->color('success')
                    ->visible(fn ($get): bool => $get('settings.api.auth_type') === ApiAuthType::API_KEY->value)
                    ->authorize(fn (?Model $record): bool => Utils::canManageApi($record))
                    ->requiresConfirmation()
                    ->modalHeading(__('data-lens::data-lens.api.generate_new_api_key'))
                    ->modalDescription(__('data-lens::data-lens.api.generate_key_warning'))
                    ->action(function ($record, $set): void {
                        if ($record && $record->exists) {
                            $apiKey = $record->generateApiKey();
                            $set('api_key_display', $apiKey);

                            Notification::make()
                                ->title(__('data-lens::data-lens.api.api_key_generated'))
                                ->body(__('data-lens::data-lens.api.api_key_generated_message'))
                                ->success()
                                ->persistent()
                                ->send();
                        }
                    }),

                Action::make('revoke_api_key')
                    ->label(__('data-lens::data-lens.api.revoke_api_key'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn ($get, $record): bool => $get('settings.api.auth_type') === ApiAuthType::API_KEY->value
                        && $record
                        && $record->getApiSettings()->hasApiKey())
                    ->authorize(fn (?Model $record): bool => Utils::canManageApi($record))
                    ->requiresConfirmation()
                    ->modalHeading(__('data-lens::data-lens.api.revoke_api_key'))
                    ->modalDescription(__('data-lens::data-lens.api.revoke_key_warning'))
                    ->action(function ($record, $set): void {
                        if ($record && $record->exists) {
                            $record->revokeApiKey();
                            $set('api_key_display', null);

                            Notification::make()
                                ->title(__('data-lens::data-lens.api.api_key_revoked'))
                                ->body(__('data-lens::data-lens.api.api_key_revoked_message'))
                                ->success()
                                ->send();
                        }
                    }),
            ])
                ->visible(fn ($get, $record): bool => $get('settings.api.enabled')
                    && $record
                    && $record->exists
                    && Utils::canManageApi($record)),
        ];
    }

    private static function getPlaceholdersSchema(): array
    {
        return [
            Placeholder::make('sanctum_instructions')
                ->label(__('data-lens::data-lens.api.sanctum_authentication'))
                ->visible(fn ($get): bool => $get('settings.api.auth_type') === ApiAuthType::SANCTUM->value)
                ->content(__('data-lens::data-lens.api.sanctum_instructions')),

            Placeholder::make('api_warning')
                ->label('⚠️ ' . __('data-lens::data-lens.api.breaking_changes_warning'))
                ->visible(fn ($get, $record): bool => $get('settings.api.enabled') && $record && $record->exists && $record->getApiSettings()->enabled)
                ->content(__('data-lens::data-lens.api.breaking_changes_description'))
                ->extraAttributes(['class' => 'text-warning-600']),
        ];
    }

    /**
     * Generate a header-based cURL example for the report data endpoint.
     */
    public static function getCurlExample(string $uuid, ?string $authType): string
    {
        $url = self::getReportDataUrl($uuid);

        return match ($authType) {
            ApiAuthType::API_KEY->value => 'curl -H "X-API-Key: YOUR_API_KEY" "' . $url . '"',
            ApiAuthType::SANCTUM->value => 'curl -H "Authorization: Bearer YOUR_TOKEN" "' . $url . '"',
            ApiAuthType::NONE->value => 'curl "' . $url . '"',
            default => '',
        };
    }

    /**
     * Generate API URL using panel-aware Laravel route naming.
     */
    public static function getReportInfoUrl(string $uuid): string
    {
        $panel = Utils::getCurrentPanel();

        if ($panel instanceof Panel) {
            try {
                return route("filament.{$panel->getId()}.data-lens.api.reports.show", ['uuid' => $uuid]);
            } catch (Exception) {
                // Fall through to manual construction
            }
        }

        // Fallback to manual URL construction
        $routeConfig = Utils::getPanelRouteConfiguration($panel);

        return url("/{$routeConfig->getApiPath()}/{$uuid}");
    }

    /**
     * Generate API data URL using panel-aware Laravel route naming.
     */
    public static function getReportDataUrl(string $uuid): string
    {
        $panel = Utils::getCurrentPanel();

        if ($panel instanceof Panel) {
            try {
                return route("filament.{$panel->getId()}.data-lens.api.reports.data", ['uuid' => $uuid]);
            } catch (Exception) {
                // Fall through to manual construction
            }
        }

        // Fallback to manual URL construction
        $routeConfig = Utils::getPanelRouteConfiguration($panel);

        return url("/{$routeConfig->getApiPath()}/{$uuid}/data");
    }
}
