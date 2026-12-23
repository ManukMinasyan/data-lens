<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;

class WidgetAuthorization
{
    public static function canViewReport(?CustomReport $report, bool $allowOwnDraft = false): bool
    {
        if (! $report instanceof CustomReport) {
            return false;
        }

        $user = auth()->user();

        if (! $user instanceof Model) {
            return false;
        }

        if ((bool) $report->getAttribute('is_draft')) {
            if (! $allowOwnDraft) {
                return false;
            }

            if (
                $report->getAttribute('creator_id') === null
                || (string) $report->getAttribute('creator_id') !== (string) $user->getKey()
            ) {
                return false;
            }
        }

        if (Utils::isTenantEnabled()) {
            $currentTenantId = TenantResolver::getTenantId();
            $reportTenantKey = $report->getTenantKey();

            if ($reportTenantKey !== null && ($currentTenantId === null || $currentTenantId !== (string) $reportTenantKey)) {
                return false;
            }
        }

        $currentPanel = Filament::getCurrentPanel();
        $reportPanelId = $report->getAttribute('panel_id');

        if ($currentPanel instanceof Panel && filled($reportPanelId) && $reportPanelId !== $currentPanel->getId()) {
            return false;
        }

        $policy = Gate::getPolicyFor($report);
        if (($policy && method_exists($policy, 'view')) || Gate::has('view')) {
            return Gate::forUser($user)->allows('view', $report);
        }

        $plugin = Utils::getPlugin();
        if ($plugin instanceof DataLensPlugin) {
            $callback = $plugin->getAccessControlCallback('view');
            if ($callback instanceof Closure) {
                $result = $callback($user, $report);

                return $result instanceof Response ? $result->allowed() : (bool) $result;
            }
        }

        return $report->isAccessibleBy($user);
    }

    public static function canViewSummary(?CustomReportSummary $summary, bool $allowOwnDraft = false): bool
    {
        if (! $summary instanceof CustomReportSummary) {
            return false;
        }

        $report = $summary->customReport;

        return $report instanceof CustomReport && self::canViewReport($report, $allowOwnDraft);
    }

    /**
     * Scope a CustomReport query for Custom Dashboard pickers (non-draft, tenant-scoped, panel-scoped).
     *
     * @param  Builder<CustomReport>  $query
     * @return Builder<CustomReport>
     */
    public static function scopeAccessibleReports(Builder $query): Builder
    {
        $query->where('is_draft', false);

        if (Utils::isTenantEnabled()) {
            $tenantId = TenantResolver::getTenantId();
            $tenantKey = Utils::getTenantKeyName();

            if ($tenantId === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where($query->qualifyColumn($tenantKey), $tenantId);
            }
        }

        $currentPanel = Filament::getCurrentPanel();

        if ($currentPanel instanceof Panel) {
            $query->where(function (Builder $panelQuery) use ($currentPanel): void {
                $panelQuery->whereNull($panelQuery->qualifyColumn('panel_id'))
                    ->orWhere($panelQuery->qualifyColumn('panel_id'), $currentPanel->getId());
            });
        }

        return $query;
    }
}
