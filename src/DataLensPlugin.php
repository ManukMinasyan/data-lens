<?php

namespace Padmission\DataLens;

use Exception;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Padmission\DataLens\Plugin\Concerns\HasAccessControlConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasAggregationConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasApiConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasDataAccessConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasExportConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasModelDirectoriesConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasPerPanelRoutes;
use Padmission\DataLens\Plugin\Concerns\HasReportInfoConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasResourceConfiguration;
use Padmission\DataLens\Plugin\Concerns\HasSchedulingConfiguration;
use Padmission\DataLens\Resources\CustomReportResource;

class DataLensPlugin implements Plugin
{
    use HasAccessControlConfiguration;
    use HasAggregationConfiguration;
    use HasApiConfiguration;
    use HasDataAccessConfiguration;
    use HasExportConfiguration;
    use HasModelDirectoriesConfiguration;
    use HasPerPanelRoutes;
    use HasReportInfoConfiguration;
    use HasResourceConfiguration;
    use HasSchedulingConfiguration;

    public static string $id = 'data-lens';

    public function getId(): string
    {
        return static::$id;
    }

    public function register(Panel $panel): void
    {
        // Set the cluster on the resource before Filament's registerToCluster()
        // runs, since the plugin isn't stored on the panel yet and there's no
        // current panel context during registration.
        CustomReportResource::configureCluster($this->cluster);

        $panel->resources([
            CustomReportResource::class,
        ]);

        // Register per-panel API routes using Filament's native routing system
        $this->registerPanelApiRoutes($panel);
    }

    public function boot(Panel $panel): void {}

    public static function make(): static
    {
        return new static;
    }

    public static function get(?string $panelId = null): static
    {
        try {
            $panel = in_array($panelId, [null, '', '0'], true) ? Filament::getCurrentOrDefaultPanel() : Filament::getPanel($panelId);

            if ($panel === null) {
                throw new Exception(__('data-lens::data-lens.exceptions.no_panel_available'));
            }

            /** @var static $plugin */
            $plugin = $panel->getPlugin(static::$id);

            if ($plugin === null) {
                throw new Exception(__('data-lens::data-lens.exceptions.plugin_not_found'));
            }

            return $plugin;
        } catch (Exception) {
            return new static;
        }
    }
}
