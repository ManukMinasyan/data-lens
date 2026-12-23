<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Models;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Padmission\DataLens\Models\CustomReport as BaseCustomReport;

/**
 * A host app's report model: it belongs to a Filament tenant and records
 * which tenant each share was made in, counting only the current tenant's.
 * Named like hosts name theirs, so the package's relationships keep their
 * `custom_report_id` foreign keys.
 */
class CustomReport extends BaseCustomReport
{
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function users(): BelongsToMany
    {
        $relation = parent::users();

        $tenantId = $this->tenant_id ?? Filament::getTenant()?->getKey();

        return $tenantId === null ? $relation : $relation->withPivotValue('tenant_id', $tenantId);
    }
}
