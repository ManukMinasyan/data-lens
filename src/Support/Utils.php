<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Closure;
use Exception;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Padmission\DataLens\Data\PanelRouteConfigurationData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CurrencyResolver;
use Padmission\DataLens\Services\TimezoneResolver;

class Utils
{
    public static function getStorageDisk(): string
    {
        return config('data-lens.storage_disk', 'local');
    }

    public static function isTenantEnabled(): bool
    {
        return config('data-lens.tenant_aware', false);
    }

    public static function getTenantKeyName(): string
    {
        return config('data-lens.column_names.tenant_foreign_key', 'tenant_id');
    }

    public static function isUserSharingEnabled(): bool
    {
        return config('data-lens.features.sharing.user_sharing_enabled', true);
    }

    public static function isTenantSharingEnabled(): bool
    {
        if (! self::isTenantEnabled()) {
            return false;
        }

        return (bool) config('data-lens.features.sharing.tenant_sharing_enabled', false)
            || self::isAutoShareWithTenant();
    }

    public static function isAutoShareWithTenant(): bool
    {
        if (! self::isTenantEnabled()) {
            return false;
        }

        return (bool) config('data-lens.features.sharing.auto_share_with_tenant', false);
    }

    public static function isApiEnabled(): bool
    {
        return self::getPlugin()?->getApiEnabled() ?? config('data-lens.api.enabled', false);
    }

    /**
     * Data Lens abilities a host policy may not define. When no policy method, gate, Gate hook or
     * plugin callback answers one, the broader abilities listed here are asked in order and the
     * first answer decides, so a host policy written before these abilities existed never lets
     * every viewer manage schedules, API keys or summaries, or share someone else's report. When none of
     * them answers either, only the report's creator may manage it (see checkPolicyOrAllow()).
     *
     * @var array<string, array<int, string>>
     */
    private const array ABILITY_FALLBACKS = [
        'manageApi' => ['update'],
        'manageSchedules' => ['schedule', 'update'],
        'createSummary' => ['update'],
        'share' => ['update'],
        'export' => ['view'],
    ];

    public static function checkPolicyOrAllow(string $ability, ?Model $model, ?Authenticatable $user = null): bool
    {
        if (! $model instanceof Model) {
            return true;
        }

        $user ??= auth()->user();

        foreach ([$ability, ...self::ABILITY_FALLBACKS[$ability] ?? []] as $candidate) {
            // A fallback has a generic name (`update`, `view`), so a host's Gate::define() for it is
            // likely about other models: only the report policy, callbacks and hooks answer it.
            $answer = self::answerAbility($candidate, $model, $user, withAfterHooks: false, withDefinedGates: $candidate === $ability);

            if ($answer !== null) {
                return $answer;
            }
        }

        // Abilities without fallbacks keep the 3.x default of allowing when nothing answers. Only
        // Gate::before (asked above) applies to them: a boolean Gate::after hook such as
        // `fn ($user) => $user->isSuperAdmin()` would otherwise deny every non-admin.
        if (! isset(self::ABILITY_FALLBACKS[$ability])) {
            return true;
        }

        // As in Laravel, a Gate::after() hook only answers what nothing else did: here, once the
        // ability and every fallback went unanswered, so a hook can't cut the fallbacks short.
        $afterAnswer = self::gateHookAnswer($ability, $model, $user);

        if ($afterAnswer !== null) {
            return $afterAnswer;
        }

        // `export` falls back to `view`, which its caller has already checked. When nothing answers
        // a management ability, the creator keeps managing their own report and nobody else may.
        return $ability === 'export' || self::isReportCreator($model, $user);
    }

    /**
     * Compares as strings, like CustomReport::isAccessibleBy(), so integer, string and UUID keys match.
     */
    private static function isReportCreator(Model $report, ?Authenticatable $user): bool
    {
        if (! $user instanceof Authenticatable) {
            return false;
        }

        $creatorId = $report->getAttribute('creator_id');

        return $creatorId !== null && (string) $creatorId === (string) $user->getAuthIdentifier();
    }

    /**
     * Ask, in Laravel's order: the Gate's before hooks, then a policy method or defined gate, then
     * a plugin authorizeUsing() callback, then (when $withAfterHooks) the Gate's after hooks. Null
     * when nothing answers. A callback that returns null does not answer.
     */
    private static function answerAbility(string $ability, Model $model, ?Authenticatable $user, bool $withAfterHooks = true, bool $withDefinedGates = true): ?bool
    {
        $policy = Gate::getPolicyFor($model);

        if (($policy && method_exists($policy, $ability)) || ($withDefinedGates && Gate::has($ability))) {
            return Gate::forUser($user)->allows($ability, $model);
        }

        $plugin = self::getPlugin();
        $callback = $plugin instanceof DataLensPlugin ? $plugin->getAccessControlCallback($ability) : null;

        // Run the callback as the ability's definition on a copy of the Gate, so Laravel runs the
        // before hooks ahead of it. Seeing whether it was reached tells a before-hook answer apart.
        $reached = false;
        $callbackResult = null;
        $gate = Gate::forUser($user);
        $gate->define($ability, function ($gateUser = null) use (&$reached, &$callbackResult, $callback, $user, $model): mixed {
            $reached = true;

            return $callbackResult = $callback instanceof Closure ? $callback($user, $model) : null;
        });

        $raw = $gate->raw($ability, [$model]);

        if (! $reached) {
            return self::nullableAccessResult($raw);
        }

        if ($callbackResult !== null) {
            return self::resolveAccessResult($callbackResult);
        }

        return $withAfterHooks ? self::nullableAccessResult($raw) : null;
    }

    /**
     * What the Gate's before/after hooks say about an ability. The ability is shadowed on a copy
     * of the Gate, so a host's unrelated Gate::define() of the same name (say `update` for its
     * own models) is never called with a Data Lens model. Null when no hook answers.
     */
    private static function gateHookAnswer(string $ability, Model | string $model, ?Authenticatable $user): ?bool
    {
        $gate = Gate::forUser($user);
        $gate->define($ability, fn ($gateUser = null): mixed => null);

        return self::nullableAccessResult($gate->raw($ability, [$model]));
    }

    /**
     * What the Gate's before hooks alone say about an ability, on a copy of the Gate with the
     * ability shadowed. Null when no before hook answers (after hooks are not consulted).
     */
    private static function gateBeforeAnswer(string $ability, Model | string $model, ?Authenticatable $user): ?bool
    {
        $reached = false;
        $gate = Gate::forUser($user);
        $gate->define($ability, function ($gateUser = null) use (&$reached): mixed {
            $reached = true;

            return null;
        });

        $raw = $gate->raw($ability, [$model]);

        return $reached ? null : self::nullableAccessResult($raw);
    }

    private static function nullableAccessResult(mixed $result): ?bool
    {
        return match (true) {
            $result instanceof Response => $result->allowed(),
            is_bool($result) => $result,
            default => null,
        };
    }

    /**
     * A callback may return a Response rather than a bool, and casting a denial
     * to bool yields true, so unwrap it before deciding.
     */
    private static function resolveAccessResult(mixed $result): bool
    {
        if ($result instanceof Response) {
            return $result->allowed();
        }

        return (bool) $result;
    }

    public static function canManageApi(?Model $report): bool
    {
        if (self::isDraft($report) || ! self::isApiEnabled()) {
            return false;
        }

        if ($report instanceof Model && ! self::userCanViewReport($report)) {
            return false;
        }

        return self::checkPolicyOrAllow('manageApi', $report);
    }

    /**
     * The schedule model's own policy, as Filament would apply it to the schedule actions:
     * consulted only when the host registered a policy defining the ability. Otherwise an
     * explicit Gate::before answer still counts, and no answer allows.
     *
     * @param  Model|class-string<Model>|null  $schedule
     */
    public static function scheduleModelAllows(string $ability, Model | string | null $schedule = null): bool
    {
        $schedule ??= DataLens::customReportScheduleModel();
        $policy = Gate::getPolicyFor($schedule);

        if (! $policy || ! method_exists($policy, $ability)) {
            return self::gateBeforeAnswer($ability, $schedule, auth()->user()) ?? true;
        }

        return Gate::allows($ability, $schedule);
    }

    public static function canManageSchedules(?Model $report): bool
    {
        if (self::isDraft($report) || ! self::getSchedulingEnabled()) {
            return false;
        }

        if ($report instanceof Model && ! self::userCanViewReport($report)) {
            return false;
        }

        return self::checkPolicyOrAllow('manageSchedules', $report);
    }

    /**
     * Fail closed: a user who cannot view the report must not manage or export it.
     * When no view policy exists, fall back to the report's own access check.
     *
     * @internal
     */
    public static function userCanViewReport(?Model $report, ?Authenticatable $user = null): bool
    {
        if (! $report instanceof Model) {
            return false;
        }

        $user ??= auth()->user();

        if (! $user instanceof Authenticatable) {
            return false;
        }

        // A policy, gate, plugin callback or Gate::before hook decides when one answers.
        $answer = self::answerAbility('view', $report, $user, withAfterHooks: false);

        if ($answer !== null) {
            return $answer;
        }

        // A Gate::after hook may grant view (say to managers), but its `false` never overrides the
        // report's own access check: a boolean `fn ($user) => $user->isSuperAdmin()` hook would
        // otherwise lock every non-admin out of their own reports.
        if (self::gateHookAnswer('view', $report, $user) === true) {
            return true;
        }

        if (method_exists($report, 'isAccessibleBy')) {
            return (bool) $report->isAccessibleBy($user instanceof Model ? $user : null);
        }

        return false;
    }

    public static function canExport(?Model $report): bool
    {
        if (! self::isExportsEnabled()) {
            return false;
        }

        if ($report instanceof Model && ! self::userCanViewReport($report)) {
            return false;
        }

        return self::checkPolicyOrAllow('export', $report);
    }

    public static function canShare(?Model $report): bool
    {
        if (self::isDraft($report) || ! self::isUserSharingEnabled()) {
            return false;
        }

        if ($report instanceof Model && ! self::userCanViewReport($report)) {
            return false;
        }

        return self::checkPolicyOrAllow('share', $report);
    }

    public static function canRemoveFromList(?Model $report): bool
    {
        if (! $report instanceof CustomReport || ! self::isUserSharingEnabled() || ! auth()->check()) {
            return false;
        }

        $userId = auth()->id();

        if ($report->getAttribute('creator_id') !== null && (string) $report->getAttribute('creator_id') === (string) $userId) {
            return false;
        }

        // Leaving the direct share would not take a tenant-shared report off the user's list.
        if (self::isTenantSharingEnabled() && (bool) $report->getAttribute('shared_with_tenant')) {
            return false;
        }

        if (self::isTenantEnabled()) {
            $tenantId = TenantResolver::getTenantId();

            if ($tenantId === null || (string) $report->getAttribute(self::getTenantKeyName()) !== $tenantId) {
                return false;
            }
        }

        $isRecipient = $report->relationLoaded('users')
            ? $report->users->contains(fn (Model $user): bool => (string) $user->getKey() === (string) $userId)
            : $report->users()->whereKey($userId)->exists();

        if (! $isRecipient) {
            return false;
        }

        return self::checkPolicyOrAllow('leave', $report);
    }

    private static function isDraft(?Model $report): bool
    {
        return $report instanceof Model && (bool) $report->getAttribute('is_draft');
    }

    public static function canUseAggregation(?Model $report): bool
    {
        if (! self::isAggregateColumnsEnabled()) {
            return false;
        }

        if ($report instanceof Model && ! self::userCanViewReport($report)) {
            return false;
        }

        return self::checkPolicyOrAllow('useAggregation', $report);
    }

    public static function canCreateSummary(?Model $report): bool
    {
        if ($report instanceof Model && ! self::userCanViewReport($report)) {
            return false;
        }

        return self::checkPolicyOrAllow('createSummary', $report);
    }

    public static function getApiWhitelistedIps(): ?array
    {
        return config('data-lens.api.ip_whitelist');
    }

    public static function allowsQueryStringApiKey(): bool
    {
        return (bool) config('data-lens.api.allow_query_string_api_key', true);
    }

    public static function integrationCustomFieldsEnabled(): bool
    {
        return config('data-lens.integrations.custom_fields', false);
    }

    public static function integrationAdvancedTablesEnabled(): bool
    {
        return config('data-lens.integrations.advanced_tables', false);
    }

    public static function isExportsEnabled(): bool
    {
        return self::getPlugin()?->getExportsEnabled() ?? config('data-lens.exports.enabled', true);
    }

    public static function getExportFormats(): array
    {
        return self::getPlugin()?->getExportFormats() ?? config('data-lens.exports.formats', ['csv', 'xlsx']);
    }

    public static function getDefaultExportFormat(): string
    {
        return self::getPlugin()?->getDefaultExportFormat() ?? config('data-lens.exports.default_format', 'csv');
    }

    public static function shouldQueueExports(): bool
    {
        return config('data-lens.exports.should_queue', false);
    }

    public static function getExportChunkSize(): int
    {
        return config('data-lens.exports.chunk_size', 500);
    }

    public static function useTimestampsInFilename(): bool
    {
        return self::getPlugin()?->getUseTimestampsInFilename() ?? config('data-lens.exports.use_timestamps_in_filename', true);
    }

    public static function getSchedulingEnabled(): bool
    {
        return self::getPlugin()?->getSchedulingEnabled() ?? config('data-lens.scheduling.enabled', false);
    }

    /**
     * Check whether an email address is permitted by the optional
     * `data-lens.scheduling.allowed_recipient_domains` allowlist.
     */
    public static function isAllowedRecipientEmail(?string $email): bool
    {
        if ($email === null || trim($email) === '' || ! str_contains($email, '@')) {
            return false;
        }

        $allowedDomains = config('data-lens.scheduling.allowed_recipient_domains', []);
        if (! is_array($allowedDomains) || $allowedDomains === []) {
            return true;
        }

        $domain = strtolower(trim(substr(strrchr($email, '@') ?: '', 1)));
        if ($domain === '') {
            return false;
        }

        foreach ($allowedDomains as $allowed) {
            if (! is_string($allowed)) {
                continue;
            }

            $normalized = strtolower(trim($allowed));
            if ($normalized === '') {
                continue;
            }

            if (str_starts_with($normalized, '.')) {
                if (str_ends_with($domain, $normalized) || $domain === ltrim($normalized, '.')) {
                    return true;
                }
            } elseif ($domain === $normalized) {
                return true;
            }
        }

        return false;
    }

    public static function isAggregateColumnsEnabled(): bool
    {
        return self::getPlugin()?->getAggregateColumnsEnabled() ?? config('data-lens.features.aggregation.columns_enabled', true);
    }

    /**
     * Which builder edits report filters: "outline" (default) or "classic",
     * the original repeater-and-modal builder.
     */
    public static function filterBuilderStyle(): string
    {
        $style = config('data-lens.features.filter_builder.style', 'outline');

        return $style === 'classic' ? 'classic' : 'outline';
    }

    public static function usesOutlineFilterBuilder(): bool
    {
        return self::filterBuilderStyle() === 'outline';
    }

    /**
     * Whether the outline builder offers a "Count matches" button, which runs
     * a COUNT query with the unsaved filters when clicked.
     */
    public static function isFilterBuilderCountEnabled(): bool
    {
        return (bool) config('data-lens.features.filter_builder.count_matches', true);
    }

    public static function isAggregateFiltersEnabled(): bool
    {
        return self::getPlugin()?->getAggregateFiltersEnabled() ?? config('data-lens.features.aggregation.filters_enabled', true);
    }

    public static function shouldShowReportInfoSection(): bool
    {
        return self::getPlugin()?->getShowReportInfoSection() ?? config('data-lens.features.report_info_section_visible', true);
    }

    public static function getNavigationLabel(): string
    {
        return self::getPlugin()?->getNavigationLabel() ?? __('data-lens::data-lens.nav.label');
    }

    public static function getNavigationIcon(): string
    {
        return self::getPlugin()?->getNavigationIcon() ?? 'heroicon-o-chart-bar';
    }

    public static function getNavigationGroup(): ?string
    {
        return self::getPlugin()?->getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return self::getPlugin()?->getNavigationSort();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::getPlugin()?->getShouldRegisterNavigation() ?? true;
    }

    public static function getCluster(): ?string
    {
        return self::getPlugin()?->getCluster();
    }

    public static function getSlug(): string
    {
        return self::getPlugin()?->getSlug() ?? 'custom-reports';
    }

    public static function getResourceLabel(): string
    {
        return self::getPlugin()?->getResourceLabel() ?? __('data-lens::data-lens.resource.label');
    }

    public static function getResourcePluralLabel(): string
    {
        return self::getPlugin()?->getResourcePluralLabel() ?? __('data-lens::data-lens.resource.plural');
    }

    public static function getModelDirectories(): array
    {
        return self::getPlugin()?->getModelDirectories() ?? [app_path('Models')];
    }

    public static function getDefaultDateFormat(): string
    {
        return config('data-lens.date_formatting.default_date_format', 'Y-m-d');
    }

    public static function getDefaultDateTimeFormat(): string
    {
        return config('data-lens.date_formatting.default_datetime_format', 'Y-m-d H:i:s');
    }

    public static function getDefaultTimeFormat(): string
    {
        return config('data-lens.date_formatting.default_time_format', 'H:i:s');
    }

    public static function shouldUseLocaleFormatting(): bool
    {
        return config('data-lens.date_formatting.use_locale_formatting', false);
    }

    public static function getDateLocale(): string
    {
        return config('data-lens.date_formatting.locale', app()->getLocale());
    }

    public static function getCurrentTimezone(): string
    {
        $timezoneResolver = app(TimezoneResolver::class);

        return $timezoneResolver->getCurrentTimezone();
    }

    public static function getCurrentCurrency(): string
    {
        return app(CurrencyResolver::class)->getCurrentCurrency();
    }

    public static function getPlugin(): ?DataLensPlugin
    {
        try {
            $panel = filament()->getCurrentPanel();
            if (! $panel instanceof Panel) {
                // Try to get the panel from the request if available
                $panelId = request()->route('panel');
                if ($panelId) {
                    $panel = filament()->getPanel($panelId);
                }
            }

            if ($panel instanceof Panel) {
                $plugin = $panel->getPlugin('data-lens');
                if ($plugin instanceof DataLensPlugin) {
                    return $plugin;
                }
            }
        } catch (Exception) {
            // Silently fail and return null
        }

        return null;
    }

    /**
     * Get per-panel route configuration for the specified or current panel.
     */
    public static function getPanelRouteConfiguration(?Panel $panel = null): PanelRouteConfigurationData
    {
        $panel ??= self::getCurrentPanel();
        $plugin = $panel?->getPlugin('data-lens');

        if ($plugin instanceof DataLensPlugin) {
            return $plugin->getPanelRouteConfiguration();
        }

        // Fallback to config file or defaults
        $apiConfig = config('data-lens.api', []);

        return PanelRouteConfigurationData::from([
            'apiPath' => $apiConfig['path'] ?? 'api/data-lens/reports',
            'middleware' => $apiConfig['middleware'] ?? [],
            'hideAuthenticationUI' => $apiConfig['hide_auth_ui'] ?? false,
        ]);
    }

    /**
     * Get the current panel context.
     */
    public static function getCurrentPanel(): ?Panel
    {
        try {
            return Filament::getCurrentPanel();
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Check if any panel uses per-panel routes.
     */
    public static function hasPerPanelRoutesConfigured(): bool
    {
        try {
            foreach (Filament::getPanels() as $panel) {
                $plugin = $panel->getPlugin('data-lens');
                if ($plugin instanceof DataLensPlugin) {
                    $routeConfig = $plugin->getPanelRouteConfiguration();

                    // Check if routes are customized
                    if ($routeConfig->enableApiRoutes &&
                        ($routeConfig->apiPath !== 'api/data-lens/reports' ||
                         $routeConfig->middleware !== null ||
                         $routeConfig->hideAuthenticationUI)) {
                        return true;
                    }
                }
            }
        } catch (Exception) {
            // Silently handle errors
        }

        return false;
    }

    public static function formatFilterValue(mixed $value, ?string $model = null, ?string $field = null): string
    {
        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            return implode(', ', array_map(fn ($v): string => self::formatFilterValue($v, $model, $field), $value));
        }

        if (! self::isDateString($value)) {
            return (string) $value;
        }

        try {
            $carbon = Carbon::parse($value);
            $format = self::getDateFormatForField($model, $field, $value);

            return $carbon->format($format);
        } catch (Exception) {
            return (string) $value;
        }
    }

    private static function getDateFormatForField(?string $model, ?string $field, string $value): string
    {
        if ($model === null || $model === '' || $field === null || $field === '') {
            return self::hasTimeComponent($value)
                ? self::getDefaultDateTimeFormat()
                : self::getDefaultDateFormat();
        }

        try {
            if (! class_exists($model)) {
                return self::hasTimeComponent($value)
                    ? self::getDefaultDateTimeFormat()
                    : self::getDefaultDateFormat();
            }

            $modelInstance = new $model;
            $casts = $modelInstance->getCasts();

            if (! isset($casts[$field])) {
                return self::hasTimeComponent($value)
                    ? self::getDefaultDateTimeFormat()
                    : self::getDefaultDateFormat();
            }

            $castType = strtolower((string) $casts[$field]);

            if (str_contains($castType, 'datetime') ||
                str_contains($castType, 'timestamp') ||
                $castType === 'datetime:Y-m-d H:i:s') {
                return self::getDefaultDateTimeFormat();
            }

            if (str_contains($castType, 'date')) {
                return self::getDefaultDateFormat();
            }

            if (str_contains($castType, 'time')) {
                return self::getDefaultTimeFormat();
            }

            return self::hasTimeComponent($value)
                ? self::getDefaultDateTimeFormat()
                : self::getDefaultDateFormat();

        } catch (Exception) {
            return self::hasTimeComponent($value)
                ? self::getDefaultDateTimeFormat()
                : self::getDefaultDateFormat();
        }
    }

    private static function hasTimeComponent(string $value): bool
    {
        return preg_match('/T\d{2}:\d{2}/', $value) === 1 ||
               preg_match('/\s\d{2}:\d{2}/', $value) === 1;
    }

    private static function isDateString(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}(T|\s)\d{2}:\d{2}:\d{2}(\.\d+)?Z?$/', $value)) {
            return true;
        }

        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
    }
}
