<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Padmission\DataLens\DataLens;

class DataLensDashboardWidgetConfiguration extends Model
{
    protected $guarded = [];

    protected $table = 'data_lens_cd_widget_configurations';

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportModel(), 'custom_report_id');
    }

    public function summary(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportSummaryModel(), 'summary_id');
    }
}
