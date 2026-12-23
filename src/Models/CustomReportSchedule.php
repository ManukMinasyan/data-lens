<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Padmission\DataLens\Data\RRuleConfigData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Services\RRuleService;
use Padmission\DataLens\Services\TimezoneResolver;
use Padmission\DataLens\Support\Utils;
use RuntimeException;

class CustomReportSchedule extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $table;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('data-lens.table_names.custom_report_schedules');
    }

    protected $attributes = [
        'status' => ScheduleStatus::ACTIVE->value,
    ];

    protected function casts(): array
    {
        return [
            'status' => ScheduleStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'last_run_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_error_at' => 'datetime',
            'next_run_at' => 'datetime',
            'settings' => 'json',
        ];
    }

    public static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {
            if (Auth::check() && ! $model->creator_id) {
                $model->creator_id = Auth::id();
            }
        });

        static::creating(function (self $model): void {
            if (empty($model->next_run_at)) {
                $model->next_run_at = app(RRuleService::class)->calculateNextOccurrence($model);
            }
        });

        static::saving(function (self $model): void {
            $model->next_run_at = app(RRuleService::class)->calculateNextOccurrence($model);
        });
    }

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportModel());
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(config('data-lens.user_model'), 'creator_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(DataLens::customReportScheduleRecipientModel(), 'report_schedule_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(DataLens::customReportScheduleHistoryModel(), 'report_schedule_id');
    }

    public function getTenantKey()
    {
        if (! Utils::isTenantEnabled()) {
            throw new RuntimeException(__('data-lens::data-lens.exceptions.tenant_functionality_not_enabled'));
        }

        return $this->getAttribute(config('data-lens.column_names.tenant_foreign_key', 'tenant_id'));
    }

    public function scopeDue(Builder $query)
    {
        $now = now('UTC');

        return $query->where('status', ScheduleStatus::ACTIVE->value)
            ->where('next_run_at', '<=', $now->format('Y-m-d H:i:s'))
            // A run on the end date can fall on the next UTC day for zones west of UTC. next_run_at stops at the end date,
            // and the command skips a run it reaches after the end date is over in the schedule's timezone.
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('end_date')
                    ->orWhere('end_date', '>=', $now->copy()->subDay()->format('Y-m-d'));
            });
    }

    public function isDue(): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        if ($this->hasExpired()) {
            return false;
        }

        return $this->isNextRunDue();
    }

    public function hasExpired(): bool
    {
        if (! $this->end_date) {
            return false;
        }

        $scheduleTimezone = app(TimezoneResolver::class)->getEffectiveTimezone($this);

        return now()->parse($this->end_date->toDateString(), $scheduleTimezone)->endOfDay()->isPast();
    }

    private function isNextRunDue(): bool
    {
        if (! $this->next_run_at) {
            return false;
        }

        return $this->next_run_at->lte(now('UTC'));
    }

    public function isActive(): bool
    {
        return $this->status === ScheduleStatus::ACTIVE;
    }

    protected function rRuleConfig(): Attribute
    {
        return Attribute::make(
            get: function (): ?RRuleConfigData {
                if (empty($this->rrule)) {
                    return null;
                }

                try {
                    return app(RRuleService::class)->parseRRule($this->rrule);
                } catch (InvalidArgumentException) {
                    return null;
                }
            }
        );
    }

    protected function recurrenceDescription(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                if (empty($this->rrule)) {
                    return 'No recurrence pattern defined';
                }

                $config = $this->r_rule_config;

                return $config instanceof RRuleConfigData ? $config->toHumanReadable() : 'Invalid recurrence pattern';
            }
        );
    }

    protected function nextRunInLocalTimezone(): Attribute
    {
        return Attribute::make(
            get: function (): ?CarbonInterface {
                if (! $this->next_run_at) {
                    return null;
                }

                return $this->convertToScheduleTimezone($this->next_run_at);
            }
        );
    }

    private function convertToScheduleTimezone(CarbonInterface $dateTime): CarbonInterface
    {
        $scheduleTimezone = app(TimezoneResolver::class)->getEffectiveTimezone($this);

        return $dateTime->copy()->setTimezone($scheduleTimezone);
    }
}
