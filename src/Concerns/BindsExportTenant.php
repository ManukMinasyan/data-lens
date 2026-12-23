<?php

declare(strict_types=1);

namespace Padmission\DataLens\Concerns;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use RuntimeException;

trait BindsExportTenant
{
    public int | string | null $tenantId = null;

    protected function bindExportTenant(DataLensExport $export): void
    {
        $this->tenantId = $export->tenant_key;
    }

    protected function applyExportTenantContext(): void
    {
        if (! Utils::isTenantEnabled()) {
            return;
        }

        $tenantKey = $this->exportTenantKey();

        if ($tenantKey === null) {
            throw new RuntimeException('DataLensExport is missing a tenant_key while tenant awareness is enabled.');
        }

        TenantResolver::setTenantContext($tenantKey);
        $this->tenantId = $tenantKey;
    }

    protected function exportTenantKey(): int | string | null
    {
        $tenantKey = $this->export->tenant_key ?? $this->tenantId;

        if ($tenantKey === null || $tenantKey === '') {
            return null;
        }

        return $tenantKey;
    }

    protected function exportIsCompleted(): bool
    {
        return $this->freshExportStatus() === ExportStatus::Completed;
    }

    protected function exportIsFinished(): bool
    {
        return $this->freshExportStatus()?->isTerminal() ?? false;
    }

    private function freshExportStatus(): ?ExportStatus
    {
        if (! $this->export->exists) {
            return null;
        }

        $export = $this->export->fresh();

        if ($export === null) {
            return null;
        }

        $this->export = $export;

        return $export->status;
    }

    // Access can be revoked while a long write or merge runs, so the requester
    // is checked again once the file exists and before it is marked complete.
    protected function requesterCanStillView(CustomReport $report, string $filePath): bool
    {
        try {
            app(ExportContext::class)->run($report, $this->export->user_id, fn (): bool => true);

            return true;
        } catch (AuthorizationException $exception) {
            Storage::disk(Utils::getStorageDisk())->delete($filePath);
            $this->fail($exception);

            return false;
        }
    }

    protected function refreshExportForUpdate(): DataLensExport
    {
        $export = $this->export->newQuery()->lockForUpdate()->find($this->export->getKey());

        if ($export === null) {
            throw new RuntimeException('DataLensExport could not be locked for update.');
        }

        $this->export = $export;

        return $export;
    }
}
