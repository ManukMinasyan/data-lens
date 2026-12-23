<?php

declare(strict_types=1);

namespace Padmission\DataLens\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Padmission\DataLens\Models\CustomReport;

class CustomReportUserAttached
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public CustomReport $report,
        public array $userIds,
        public Model $attachedBy
    ) {}
}
