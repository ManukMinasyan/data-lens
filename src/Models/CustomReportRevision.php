<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Padmission\DataLens\DataLens;

class CustomReportRevision extends Model
{
    protected $guarded = ['id'];

    protected $table;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('data-lens.table_names.custom_report_revisions', 'custom_report_revisions');
    }

    protected function casts(): array
    {
        return [
            'definition' => 'array',
            'change_summary' => 'array',
        ];
    }

    public function customReport(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportModel(), 'custom_report_id');
    }
}
