<?php

declare(strict_types=1);

namespace Padmission\DataLens\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;

class ExportProgress extends Component
{
    #[Locked]
    public CustomReport $report;

    #[On('data-lens-export-started')]
    public function refreshExports(): void {}

    public function render(): View
    {
        $exports = $this->recentExports();

        return view('data-lens::livewire.export-progress', [
            'exports' => $exports,
            'polling' => $exports->contains(fn (DataLensExport $export): bool => $export->status->isActive()),
        ]);
    }

    /** @return Collection<int, DataLensExport> */
    protected function recentExports(): Collection
    {
        $user = auth()->user();

        if (! $user instanceof Model || Gate::denies('view', $this->report) || ! Utils::canExport($this->report)) {
            return new Collection;
        }

        $query = DataLensExport::query()
            ->where('custom_report_id', $this->report->getKey())
            ->where('user_type', $user->getMorphClass())
            ->where('user_id', $user->getKey());

        if (Utils::isTenantEnabled()) {
            $reportTenantKey = $this->report->getTenantKey();

            if ($reportTenantKey === null || $reportTenantKey === '') {
                return new Collection;
            }

            $activeTenantId = TenantResolver::getTenantId();
            if ($activeTenantId !== null && (string) $reportTenantKey !== $activeTenantId) {
                return new Collection;
            }

            $query->where('tenant_key', $reportTenantKey);
        }

        $active = array_map(fn (ExportStatus $status): string => $status->value, ExportStatus::activeCases());

        return $query
            ->with('user')
            ->orderByRaw('CASE WHEN status IN (?, ?, ?) THEN 0 ELSE 1 END', $active)
            ->latest('id')
            ->limit(5)
            ->get();
    }
}
