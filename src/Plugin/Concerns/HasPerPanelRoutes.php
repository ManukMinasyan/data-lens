<?php

declare(strict_types=1);

namespace Padmission\DataLens\Plugin\Concerns;

use Filament\Panel;
use Illuminate\Support\Facades\Route;
use Padmission\DataLens\Data\PanelRouteConfigurationData;
use Padmission\DataLens\Http\Controllers\Api\ReportController;

/**
 * Adds per-panel route configuration capabilities to the DataLensPlugin.
 *
 * This trait enables enterprise-grade flexibility by allowing each Filament panel
 * to have completely different API route configurations, middleware stacks,
 * and authentication systems.
 */
trait HasPerPanelRoutes
{
    protected ?PanelRouteConfigurationData $panelRouteConfiguration = null;

    /**
     * Set the complete panel route configuration.
     */
    public function panelRouteConfiguration(PanelRouteConfigurationData $config): static
    {
        $this->panelRouteConfiguration = $config;

        return $this;
    }

    /**
     * Set custom API path (e.g., 'system/api/internal/reports').
     */
    public function apiPath(string $path): static
    {
        $this->ensurePanelRouteConfiguration();
        $this->panelRouteConfiguration = PanelRouteConfigurationData::from([
            ...$this->panelRouteConfiguration->toArray(),
            'apiPath' => $path,
        ]);

        return $this;
    }

    /**
     * Set middleware stack for API routes.
     */
    public function apiMiddleware(array $middleware): static
    {
        $this->ensurePanelRouteConfiguration();
        $this->panelRouteConfiguration = PanelRouteConfigurationData::from([
            ...$this->panelRouteConfiguration->toArray(),
            'middleware' => $middleware,
        ]);

        return $this;
    }

    /**
     * Hide authentication UI components in the admin panel.
     * Useful when authentication is handled by external systems.
     */
    public function hideAuthenticationUI(bool $hide = true): static
    {
        $this->ensurePanelRouteConfiguration();
        $this->panelRouteConfiguration = PanelRouteConfigurationData::from([
            ...$this->panelRouteConfiguration->toArray(),
            'hideAuthenticationUI' => $hide,
        ]);

        return $this;
    }

    /**
     * Disable API routes entirely for this panel.
     */
    public function disableApiRoutes(bool $disable = true): static
    {
        $this->ensurePanelRouteConfiguration();
        $this->panelRouteConfiguration = PanelRouteConfigurationData::from([
            ...$this->panelRouteConfiguration->toArray(),
            'enableApiRoutes' => ! $disable,
        ]);

        return $this;
    }

    /**
     * Get the current panel route configuration.
     */
    public function getPanelRouteConfiguration(): PanelRouteConfigurationData
    {
        return $this->panelRouteConfiguration ?? new PanelRouteConfigurationData;
    }

    /**
     * Register API routes for this panel using Filament's native per-panel routing.
     *
     * This method leverages Filament's built-in panel route system to create
     * completely isolated API endpoints per panel with their own middleware.
     */
    public function registerPanelApiRoutes(Panel $panel): void
    {
        $routeConfig = $this->getPanelRouteConfiguration();

        // Skip if API routes or API feature are disabled for this panel
        if (! $routeConfig->enableApiRoutes || ! $this->getApiEnabled()) {
            return;
        }

        // Use Filament's native per-panel routing system
        $panel->routes(function () use ($routeConfig): void {
            Route::prefix($routeConfig->getApiPath())
                ->name('data-lens.api.')
                ->middleware($routeConfig->getApiMiddleware())
                ->group(function (): void {
                    // Report metadata endpoint
                    Route::get('{uuid}', [ReportController::class, 'show'])
                        ->name('reports.show')
                        ->where('uuid', '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}');

                    // Report data endpoint
                    Route::get('{uuid}/data', [ReportController::class, 'data'])
                        ->name('reports.data')
                        ->where('uuid', '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}');
                });
        });
    }

    /**
     * Ensure the panel route configuration is initialized.
     */
    private function ensurePanelRouteConfiguration(): void
    {
        $this->panelRouteConfiguration ??= new PanelRouteConfigurationData;
    }
}
