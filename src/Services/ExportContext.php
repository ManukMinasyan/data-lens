<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Closure;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\CustomFieldTenantConstraint;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Services\TenantContextService;
use RuntimeException;
use Throwable;

class ExportContext
{
    public function run(CustomReport $report, int | string | null $requesterId, Closure $callback): mixed
    {
        $panel = filament()->getCurrentPanel();
        $tenant = filament()->getTenant();
        $auth = Auth::getFacadeRoot();
        $defaultGuard = Auth::getDefaultDriver();
        $driver = app()->resolved('auth.driver') ? app('auth.driver') : null;
        $contextKey = config('data-lens.tenant_context.key', 'tenant_id');
        $hadTenant = Context::has($contextKey);
        $tenantId = Context::get($contextKey);
        $previousOverrideTenantId = TenantResolver::getOverrideTenantId();
        $hasCustomFieldsTenantService = class_exists(TenantContextService::class);
        $previousCustomFieldsTenantId = $hasCustomFieldsTenantService ? CustomFieldTenantConstraint::boundTenantId() : null;
        $previousCustomFieldsResolver = $hasCustomFieldsTenantService ? CustomFieldTenantConstraint::boundTenantResolver() : null;

        $exportAuth = clone $auth;
        $exportAuth->forgetGuards();

        try {
            Auth::swap($exportAuth);
            app()->forgetInstance('auth.driver');
            $report = $report->fresh() ?? throw new AuthorizationException('Export report is unavailable.');
            $panelId = $report->getAttribute('panel_id');
            if (! in_array($panelId, [null, '', '0'], true)) {
                try {
                    $exportPanel = filament()->getPanel($panelId);
                } catch (Throwable $exception) {
                    throw new RuntimeException("Failed to resolve Filament panel '{$panelId}' for report export.", 0, $exception);
                }
                if (! $exportPanel instanceof Panel) {
                    throw new RuntimeException("Filament panel '{$panelId}' is not registered for report export.");
                }
                filament()->setCurrentPanel($exportPanel);
            } else {
                filament()->setCurrentPanel(null);
            }
            $guardName = filament()->getCurrentPanel()?->getAuthGuard() ?? $defaultGuard;
            Auth::shouldUse($guardName);
            $this->bindReportTenant($report);
            $user = $this->resolveUser($requesterId);
            Auth::guard($guardName)->setUser($user);
            $this->bindTenant($report, $user);
            if (! Utils::userCanViewReport($report, $user)) {
                throw new AuthorizationException('This action is unauthorized.');
            }

            return $callback($report, $user);
        } finally {
            try {
                Auth::swap($auth);
            } finally {
                Auth::setDefaultDriver($defaultGuard);
                app()->forgetInstance('auth.driver');

                try {
                    if ($driver !== null) {
                        app()->instance('auth.driver', $driver);
                    }
                } finally {
                    filament()->setCurrentPanel($panel);
                    filament()->setTenant($tenant, isQuiet: true);
                    $hadTenant ? Context::add($contextKey, $tenantId) : Context::forget($contextKey);
                    TenantResolver::setOverrideTenantId($previousOverrideTenantId);
                    if ($hasCustomFieldsTenantService) {
                        CustomFieldTenantConstraint::restoreBinding($previousCustomFieldsTenantId, $previousCustomFieldsResolver);
                    }
                }
            }
        }
    }

    protected function resolveUser(int | string | null $requesterId): Model & Authenticatable
    {
        if ($requesterId === null) {
            throw new AuthorizationException('An export requester is required.');
        }
        $class = config('data-lens.user_model');
        $user = $class::query()->find($requesterId);
        if (! $user instanceof Model || ! $user instanceof Authenticatable) {
            throw new AuthorizationException('The export requester is unavailable.');
        }

        return $user;
    }

    protected function bindTenant(CustomReport $report, Model & Authenticatable $user): void
    {
        $this->bindReportTenant($report);
    }

    protected function bindReportTenant(CustomReport $report): void
    {
        if (Utils::isTenantEnabled()) {
            $tenantId = $report->getAttribute(Utils::getTenantKeyName());
            if (! filled($tenantId)) {
                throw new AuthorizationException('An export tenant is required.');
            }
            TenantResolver::setTenantContext($tenantId);
            TenantResolver::setOverrideTenantId($tenantId);

            if (class_exists(TenantContextService::class)) {
                CustomFieldTenantConstraint::bindTenant($tenantId);
            }

            $tenantModelClass = filament()->getCurrentPanel()?->getTenantModel();
            if (is_string($tenantModelClass) && is_subclass_of($tenantModelClass, Model::class)) {
                $tenantModel = $tenantModelClass::query()->find($tenantId);
                if ($tenantModel instanceof Model) {
                    filament()->setTenant($tenantModel, isQuiet: true);
                }
            }
        }
    }
}
