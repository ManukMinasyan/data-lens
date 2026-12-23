<?php

declare(strict_types=1);

namespace Padmission\DataLens\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Removing a report from your list only deletes a pivot row, which fires no model event,
 * so hosts that keep an audit trail listen for this instead.
 */
class CustomReportRemovedFromList
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Model $report,
        public Authenticatable $user,
    ) {}
}
