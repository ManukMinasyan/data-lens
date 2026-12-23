<?php

declare(strict_types=1);

namespace Padmission\DataLens;

use Closure;
use Exception;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\Enums\ReportContext;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Jobs\MergeExportPartsJob;
use Padmission\DataLens\Jobs\NotifyExportCompleteJob;
use Padmission\DataLens\Jobs\NotifyExportFailedJob;
use Padmission\DataLens\Jobs\StreamingExportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\CustomReportUser;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Filters\BuiltInFilterValues;
use Padmission\DataLens\Support\Utils;

class DataLens
{
    public static string $customReportModel = CustomReport::class;

    public static string $customReportUserModel = CustomReportUser::class;

    public static string $customReportScheduleModel = CustomReportSchedule::class;

    public static string $customReportScheduleRecipientModel = CustomReportScheduleRecipient::class;

    public static string $customReportScheduleHistoryModel = CustomReportScheduleHistory::class;

    public static string $customReportSummaryModel = CustomReportSummary::class;

    public static string $customReportExportClass = CustomReportExport::class;

    public static string $streamingExportJobClass = StreamingExportJob::class;

    public static string $exportRangeJobClass = ExportRangeJob::class;

    public static string $mergeExportPartsJobClass = MergeExportPartsJob::class;

    public static string $notifyExportCompleteJobClass = NotifyExportCompleteJob::class;

    public static string $notifyExportFailedJobClass = NotifyExportFailedJob::class;

    public static ?string $tenantModel = null;

    public static mixed $configureTableUsing = null;

    public static mixed $timezoneResolver = null;

    public static mixed $currencyResolver = null;

    public static ?Closure $connectionResolver = null;

    public static mixed $showAllReportsTabWhen = null;

    /**
     * @var array<string, DynamicValueDefinition>
     */
    public static array $filterValues = [];

    public static function customReportModel(): string
    {
        return static::$customReportModel;
    }

    public static function newCustomReportModel(): mixed
    {
        $model = static::customReportModel();

        return new $model;
    }

    public static function useCustomReportModel(string $model): static
    {
        static::$customReportModel = $model;

        return new static;
    }

    public static function customReportUserModel(): string
    {
        return static::$customReportUserModel;
    }

    public static function newCustomReportUserModel(): mixed
    {
        $model = static::customReportUserModel();

        return new $model;
    }

    public static function useCustomReportUserModel(string $model): static
    {
        static::$customReportUserModel = $model;

        return new static;
    }

    public static function customReportScheduleModel(): string
    {
        return static::$customReportScheduleModel;
    }

    public static function newCustomReportScheduleModel(): mixed
    {
        $model = static::customReportScheduleModel();

        return new $model;
    }

    public static function useCustomReportScheduleModel(string $model): static
    {
        static::$customReportScheduleModel = $model;

        return new static;
    }

    public static function customReportScheduleRecipientModel(): string
    {
        return static::$customReportScheduleRecipientModel;
    }

    public static function newCustomReportScheduleRecipientModel(): mixed
    {
        $model = static::customReportScheduleRecipientModel();

        return new $model;
    }

    public static function useCustomReportScheduleRecipientModel(string $model): static
    {
        static::$customReportScheduleRecipientModel = $model;

        return new static;
    }

    public static function customReportScheduleHistoryModel(): string
    {
        return static::$customReportScheduleHistoryModel;
    }

    public static function newCustomReportScheduleHistoryModel(): mixed
    {
        $model = static::customReportScheduleHistoryModel();

        return new $model;
    }

    public static function useCustomReportScheduleHistoryModel(string $model): static
    {
        static::$customReportScheduleHistoryModel = $model;

        return new static;
    }

    public static function customReportSummaryModel(): string
    {
        return static::$customReportSummaryModel;
    }

    public static function newCustomReportSummaryModel(): mixed
    {
        $model = static::customReportSummaryModel();

        return new $model;
    }

    public static function useCustomReportSummaryModel(string $model): static
    {
        static::$customReportSummaryModel = $model;

        return new static;
    }

    public static function tenantModel(): ?string
    {
        return static::$tenantModel;
    }

    /**
     * Get a new instance of the tenant model.
     *
     * @throws Exception
     */
    public static function newTenantModel(): mixed
    {
        $model = static::tenantModel();

        if ($model === null) {
            throw new Exception(__('data-lens::data-lens.exceptions.tenant_model_not_set'));
        }

        return new $model;
    }

    public static function useTenantModel(string $model): static
    {
        static::$tenantModel = $model;

        return new static;
    }

    public static function configureTableUsing(callable $callback): static
    {
        static::$configureTableUsing = $callback;

        return new static;
    }

    public static function configureTable(): ?callable
    {
        return static::$configureTableUsing ?? fn (Table $table): Table => $table;
    }

    /**
     * Adds an All Reports tab to the Custom Reports list for the users the
     * callback approves (an administrator, say). The tab lists every report in
     * the current tenant, not only the user's own and shared ones, and is never
     * the tab the list opens on. Opening or acting on a report still goes
     * through the report policy. Pass `null` to remove the tab.
     */
    public static function showAllReportsTabWhen(?callable $callback): static
    {
        static::$showAllReportsTabWhen = $callback;

        return new static;
    }

    public static function shouldShowAllReportsTab(): bool
    {
        if (! is_callable(static::$showAllReportsTabWhen) || ! auth()->check()) {
            return false;
        }

        return (bool) call_user_func(static::$showAllReportsTabWhen);
    }

    /**
     * Register a timezone resolver callback for multi-tenant applications.
     * This callback should return a valid PHP timezone identifier.
     */
    public static function setTimezoneResolver(callable $callback): static
    {
        static::$timezoneResolver = $callback;

        return new static;
    }

    public static function getTimezoneResolver(): mixed
    {
        return static::$timezoneResolver;
    }

    public static function getTimezone(): string
    {
        return Utils::getCurrentTimezone();
    }

    /**
     * Register a currency resolver callback for multi-tenant applications.
     * This callback should return a valid 3-letter ISO 4217 currency code.
     */
    public static function setCurrencyResolver(callable $callback): static
    {
        static::$currencyResolver = $callback;

        return new static;
    }

    public static function getCurrencyResolver(): mixed
    {
        return static::$currencyResolver;
    }

    public static function getCurrency(): string
    {
        return Utils::getCurrentCurrency();
    }

    public static function registerFilterValue(DynamicValueDefinition $definition): static
    {
        static::$filterValues[$definition->getName()] = $definition;

        return new static;
    }

    /**
     * @return array<string, DynamicValueDefinition>
     */
    public static function getFilterValues(): array
    {
        return array_merge(BuiltInFilterValues::all(), static::$filterValues);
    }

    public static function getFilterValue(string $name): ?DynamicValueDefinition
    {
        return static::getFilterValues()[$name] ?? null;
    }

    public static function resetFilterValues(): void
    {
        static::$filterValues = [];
    }

    public static function customReportExportClass(): string
    {
        return static::$customReportExportClass;
    }

    public static function newCustomReportExport(CustomReport $report, ?string $format, ReportContext $context = ReportContext::EXPORT): mixed
    {
        $class = static::customReportExportClass();
        $format = is_string($format) ? strtolower($format) : $format;

        return new $class($report, $format, $context);
    }

    public static function useCustomReportExportClass(string $class): static
    {
        static::$customReportExportClass = $class;

        return new static;
    }

    public static function streamingExportJobClass(): string
    {
        return static::$streamingExportJobClass;
    }

    public static function useStreamingExportJobClass(string $class): static
    {
        static::$streamingExportJobClass = $class;

        return new static;
    }

    public static function exportRangeJobClass(): string
    {
        return static::$exportRangeJobClass;
    }

    public static function useExportRangeJobClass(string $class): static
    {
        static::$exportRangeJobClass = $class;

        return new static;
    }

    public static function mergeExportPartsJobClass(): string
    {
        return static::$mergeExportPartsJobClass;
    }

    public static function useMergeExportPartsJobClass(string $class): static
    {
        static::$mergeExportPartsJobClass = $class;

        return new static;
    }

    public static function notifyExportCompleteJobClass(): string
    {
        return static::$notifyExportCompleteJobClass;
    }

    public static function useNotifyExportCompleteJobClass(string $class): static
    {
        static::$notifyExportCompleteJobClass = $class;

        return new static;
    }

    public static function notifyExportFailedJobClass(): string
    {
        return static::$notifyExportFailedJobClass;
    }

    public static function useNotifyExportFailedJobClass(string $class): static
    {
        static::$notifyExportFailedJobClass = $class;

        return new static;
    }

    public static function resolveConnectionUsing(Closure $resolver): static
    {
        static::$connectionResolver = $resolver;

        return new static;
    }

    public static function clearConnectionResolver(): void
    {
        static::$connectionResolver = null;
    }

    public static function resolveConnectionFor(Model $model): ?string
    {
        if (ModelService::isDataLensModel($model::class)) {
            return $model->getConnectionName();
        }

        if (static::$connectionResolver instanceof Closure) {
            $resolved = self::nonEmptyConnectionName((static::$connectionResolver)($model));

            if ($resolved !== null) {
                return $resolved;
            }
        }

        $configured = self::nonEmptyConnectionName(config('data-lens.db_connection'));

        if ($configured !== null) {
            return $configured;
        }

        return $model->getConnectionName();
    }

    /**
     * Connection name safe to put in a cache key. A model with no override and
     * no explicit connection reports null from resolveConnectionFor(); using
     * the literal "default" there collides with a connection that is actually
     * named default while the application default is something else.
     */
    public static function resolvedConnectionName(Model $model): string
    {
        return self::resolveConnectionFor($model) ?? (string) config('database.default');
    }

    private static function nonEmptyConnectionName(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        $name = trim($name);

        return $name === '' ? null : $name;
    }
}
