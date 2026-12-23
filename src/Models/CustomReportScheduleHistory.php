<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;

class CustomReportScheduleHistory extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $table;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('data-lens.table_names.custom_report_schedule_history');
    }

    protected $attributes = [
        'status' => ScheduleHistoryStatus::SUCCESS->value,
    ];

    protected function casts(): array
    {
        return [
            'executed_at' => 'datetime',
            'completed_at' => 'datetime',
            'status' => ScheduleHistoryStatus::class,
            'recipient_count' => 'integer',
            'file_size' => 'integer',
            'processing_time' => 'integer',
            'email_sent' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportScheduleModel(), 'report_schedule_id');
    }

    public function isSuccess(): bool
    {
        return $this->status === 'success';
    }
}
