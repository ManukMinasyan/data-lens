<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Filament\Models\Contracts\HasTenants;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Padmission\DataLens\Casts\ColumnDataCast;
use Padmission\DataLens\Casts\FilterDataCast;
use Padmission\DataLens\Concerns\HasApiAccess;
use Padmission\DataLens\Data\SettingsData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Observers\CustomReportObserver;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use RuntimeException;

use function config;

#[ObservedBy(CustomReportObserver::class)]
class CustomReport extends Model
{
    use HasApiAccess;
    use HasFactory;

    protected $guarded = ['id'];

    protected $table;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('data-lens.table_names.custom_reports');

        // Ensure we use the configured default connection for tests
        if (! isset($this->connection)) {
            $this->setConnection(config('database.default'));
        }
    }

    protected function casts(): array
    {
        return [
            'settings' => SettingsData::class,
            'columns' => ColumnDataCast::class,
            'filters' => FilterDataCast::class,
            'shared_with_tenant' => 'boolean',
            'tenant_share_announced_at' => 'datetime',
            'is_draft' => 'boolean',
        ];
    }

    public function results(): HasMany
    {
        return $this->hasMany($this->data_model);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(config('data-lens.user_model'), 'creator_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            config('data-lens.user_model'),
            config('data-lens.table_names.custom_report_user'),
            'custom_report_id',
            'user_id'
        )->using(DataLens::customReportUserModel());
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(DataLens::customReportScheduleModel());
    }

    public function summaries(): HasMany
    {
        return $this->hasMany(DataLens::customReportSummaryModel());
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportModel(), 'draft_of_id');
    }

    public function workingCopies(): HasMany
    {
        return $this->hasMany(DataLens::customReportModel(), 'draft_of_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(CustomReportRevision::class, 'custom_report_id')->orderBy('id');
    }

    public function isWorkingCopy(): bool
    {
        return (bool) $this->getAttribute('is_draft') && $this->getAttribute('draft_of_id') !== null;
    }

    public function scopeTenantShared(Builder $query): Builder
    {
        return $query->where('shared_with_tenant', true);
    }

    public function tenantMembers(): ?Builder
    {
        $tenantKey = Utils::getTenantKeyName();
        $tenantId = $this->getAttribute($tenantKey);

        if (! Utils::isTenantEnabled() || $tenantId === null) {
            return null;
        }

        $userModel = config('data-lens.user_model');
        $user = new $userModel;

        return $userModel::query()
            ->where($user->qualifyColumn($tenantKey), $tenantId)
            ->when($this->getAttribute('creator_id'), fn (Builder $query, mixed $creatorId): Builder => $query->where($user->getQualifiedKeyName(), '!=', $creatorId));
    }

    public function isAccessibleBy(?Model $user): bool
    {
        if (! $user instanceof Model) {
            return false;
        }

        if (Utils::isTenantEnabled() && ! $this->belongsToUserTenant($user)) {
            return false;
        }

        if ($this->creator_id !== null && (string) $this->creator_id === (string) $user->getKey()) {
            return true;
        }

        if ($this->getAttribute('is_draft')) {
            return false;
        }

        if (Utils::isUserSharingEnabled() && $this->users->contains($user->getKeyName(), $user->getKey())) {
            return true;
        }

        if (Utils::isTenantSharingEnabled() && (bool) $this->shared_with_tenant) {
            $tenantKey = Utils::getTenantKeyName();

            if ($user->getAttribute($tenantKey) !== null
                && (string) $user->getAttribute($tenantKey) === (string) $this->getAttribute($tenantKey)) {
                return true;
            }
        }

        return false;
    }

    private function belongsToUserTenant(Model $user): bool
    {
        $tenantKey = Utils::getTenantKeyName();
        $reportTenantId = $this->getAttribute($tenantKey);

        // Reports without a tenant key (e.g. global/admin reports) are not bound to one tenant.
        if ($reportTenantId === null || $reportTenantId === '') {
            return true;
        }

        $userTenantId = $user->getAttribute($tenantKey);

        if ($userTenantId !== null && $userTenantId !== '') {
            return (string) $userTenantId === (string) $reportTenantId;
        }

        // Support Filament HasTenants pivot-based multi-tenancy when users have no direct tenant_id column.
        if ($user instanceof HasTenants) {
            $tenantModel = filament()->getCurrentPanel()?->getTenantModel();

            if (is_string($tenantModel) && is_subclass_of($tenantModel, Model::class)) {
                $tenant = $tenantModel::query()->find($reportTenantId);

                if ($tenant instanceof Model) {
                    return $user->canAccessTenant($tenant);
                }
            }
        }

        // Fall back to the active tenant context if user has no tenant column and isn't HasTenants.
        $currentTenantId = TenantResolver::getTenantId();

        return $currentTenantId === null || $currentTenantId === (string) $reportTenantId;
    }

    public function getTenantKey()
    {
        if (! Utils::isTenantEnabled()) {
            throw new RuntimeException(__('data-lens::data-lens.exceptions.tenant_functionality_not_enabled'));
        }

        $attribute = $this->getAttribute(Utils::getTenantKeyName());

        if (filled($attribute)) {
            return $attribute;
        }

        return TenantResolver::getTenantId();
    }

    protected static function boot(): void
    {
        parent::boot();

        static::updated(function (CustomReport $report): void {
            if (! $report->isDirty(['filters', 'columns', 'data_model'])) {
                return;
            }

            $summaryIds = $report->summaries()->pluck('id')->all();

            // Reset through the relation (the report's connection) and before the cache store,
            // so a failing store can't leave the database-level summary cache populated.
            if ($summaryIds !== []) {
                $report->summaries()
                    ->whereIn('id', $summaryIds)
                    ->where(fn ($query) => $query->whereNotNull('cached_at')->orWhereNotNull('cached_data'))
                    ->update([
                        'cached_data' => null,
                        'cached_at' => null,
                    ]);
            }

            CacheManager::clearReportCaches([$report->id], $summaryIds);
        });
    }
}
