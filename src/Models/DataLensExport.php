<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Enums\LogicOperator;

/**
 * @property int $id
 * @property int $custom_report_id
 * @property int|string|null $user_id
 * @property string|null $user_type
 * @property string|null $tenant_key
 * @property string $format
 * @property ExportStatus $status
 * @property int $total_rows
 * @property int $processed_rows
 * @property string|null $batch_id
 * @property string|null $file_path
 * @property string|null $error
 * @property array<int, int>|null $processed_parts
 * @property string|null $report_fingerprint
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class DataLensExport extends Model
{
    protected $guarded = [];

    protected $table;

    protected $attributes = [
        'total_rows' => 0,
        'processed_rows' => 0,
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('data-lens.table_names.data_lens_exports', 'data_lens_exports');
    }

    protected function casts(): array
    {
        return [
            'status' => ExportStatus::class,
            'processed_parts' => 'array',
        ];
    }

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportModel(), 'custom_report_id');
    }

    public function user(): MorphTo
    {
        return $this->morphTo();
    }

    public static function fingerprintOf(CustomReport $report): string
    {
        return hash('sha256', json_encode([
            $report->getRawOriginal('data_model'),
            $report->getRawOriginal('columns'),
            $report->getRawOriginal('filters'),
            $report->settings?->filters->globalLogicOperator ?? LogicOperator::OR,
        ], JSON_THROW_ON_ERROR));
    }

    public function reportChangedSince(CustomReport $report): bool
    {
        return $this->report_fingerprint !== null
            && ! hash_equals($this->report_fingerprint, self::fingerprintOf($report));
    }

    public function hasRecordedEveryPart(int $partsCount): bool
    {
        if ($partsCount <= 0) {
            return true;
        }

        return array_diff(range(0, $partsCount - 1), array_keys($this->processed_parts ?? [])) === [];
    }

    // A lost queue message or a killed worker leaves an export active forever,
    // which would block that user's next export of the report.
    /** @param  Builder<DataLensExport>  $query */
    public function scopeStale(Builder $query): void
    {
        $minutes = max(1, (int) config('data-lens.exports.stale_after_minutes', 360));

        $query
            ->whereIn('status', ExportStatus::activeCases())
            ->where('updated_at', '<', now()->subMinutes($minutes));
    }

    /** @param  Builder<DataLensExport>|null  $query */
    public static function failStale(?Builder $query = null): int
    {
        return ($query ?? static::query())->stale()->update([
            'status' => ExportStatus::Failed,
            'error' => 'The export stopped making progress and was marked failed.',
        ]);
    }

    // Only the caller that moves an active export to Failed gets true, so two
    // failure paths racing on one export send one notice between them.
    public function markFailed(string $error): bool
    {
        if (! $this->exists) {
            $this->forceFill(['status' => ExportStatus::Failed, 'error' => mb_substr($error, 0, 500)]);

            return true;
        }

        $failed = $this->newQuery()
            ->whereKey($this->getKey())
            ->whereIn('status', ExportStatus::activeCases())
            ->update(['status' => ExportStatus::Failed, 'error' => mb_substr($error, 0, 500)]) === 1;

        $this->refresh();

        return $failed;
    }

    public function progressPercent(): int
    {
        if ($this->total_rows === 0) {
            return $this->status === ExportStatus::Completed ? 100 : 0;
        }

        return (int) min(100, floor($this->processed_rows / $this->total_rows * 100));
    }
}
