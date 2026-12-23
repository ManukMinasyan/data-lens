<?php

declare(strict_types=1);

namespace Padmission\DataLens\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Padmission\DataLens\DataLens;

class CustomReportScheduleRecipient extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $table;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('data-lens.table_names.custom_report_schedule_recipients');
    }

    protected $casts = [
        'email' => 'string',
        'name' => 'string',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DataLens::customReportScheduleModel(), 'report_schedule_id');
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->name ?: $this->email;
    }

    public function getDisplayAddressAttribute(): string
    {
        if ($this->name) {
            return "{$this->name} <{$this->email}>";
        }

        return $this->email;
    }
}
