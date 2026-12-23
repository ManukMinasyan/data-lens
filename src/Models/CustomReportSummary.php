<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Padmission\DataLens\Data\Summaries\SummaryData;
use Padmission\DataLens\Data\Widgets\WidgetCollectionData;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\CacheManager;

class CustomReportSummary extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $touches = ['customReport'];

    protected $table;

    protected $casts = [
        'configuration' => 'array',
        'widget_configurations' => 'array',
        'cached_data' => 'array',
        'cache_enabled' => 'boolean',
        'cached_at' => 'datetime',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('data-lens.table_names.custom_report_summaries');
    }

    protected static function boot(): void
    {
        parent::boot();

        // Clear cache when summary configuration is updated
        static::updated(function (CustomReportSummary $summary): void {
            if ($summary->isDirty(['configuration', 'name'])) {
                CacheManager::clearSummaryCache($summary->id);
            }
        });

        // Clear cache when summary is deleted
        static::deleted(function (CustomReportSummary $summary): void {
            CacheManager::clearSummaryCache($summary->id);
        });
    }

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportModel(), 'custom_report_id');
    }

    public function sourceSummary(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportSummaryModel(), 'source_summary_id');
    }

    public function getSummaryData(): SummaryData
    {
        return SummaryData::fromModel($this);
    }

    public function getWidgets(): WidgetCollectionData
    {
        return WidgetCollectionData::fromArray($this->widget_configurations ?? []);
    }

    public function getActiveWidgetsForPlacement(string $placement): Collection
    {
        return $this->getWidgets()
            ->forPlacement($placement)
            ->filter(fn (WidgetData $widget): bool => $widget->isActive);
    }
}
