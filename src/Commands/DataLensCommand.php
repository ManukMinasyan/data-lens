<?php

namespace Padmission\DataLens\Commands;

use Exception;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class DataLensCommand extends Command
{
    public $signature = 'data-lens:install {--force : Force the operation to run}';

    public $description = 'Interactive installation for Data Lens package with Filament setup';

    public function __construct(protected Filesystem $files)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('🚀 Data Lens Interactive Installation');
        $this->newLine();

        // Step 1: Detect and select panels
        $selectedPanels = $this->detectAndSelectPanels();

        if ($selectedPanels === []) {
            $this->error('❌ No panels available for installation. Installation cancelled.');

            return self::FAILURE;
        }

        // Step 2: Publish migrations and config
        $this->publishPackageFiles();

        // Step 3: Run migrations
        $this->runMigrations();

        // Step 4: Configuration choice
        $useDefaults = $this->confirm('Use default configuration? (Skip detailed setup)', true);

        if ($useDefaults) {
            $resourceConfig = $this->getDefaultConfiguration();
        } else {
            // Step 5a: Configure resource settings
            $resourceConfig = $this->configureResourceSettings();

            // Step 5b: Configure API access
            $apiConfig = $this->configureApiAccess();
            $resourceConfig = array_merge($resourceConfig, $apiConfig);

            // Step 5c: Configure exports
            $exportConfig = $this->configureExports();
            $resourceConfig = array_merge($resourceConfig, $exportConfig);

            // Step 5d: Configure scheduling
            $schedulingConfig = $this->configureScheduling();
            $resourceConfig = array_merge($resourceConfig, $schedulingConfig);
        }

        // Step 6: Register plugin with selected panels
        $this->registerPluginWithPanels($selectedPanels, $resourceConfig);

        // Step 7: Generate policy if requested
        $this->offerPolicyGeneration();

        // Step 8: Suggest additional configuration
        $this->suggestAdditionalConfiguration();

        $this->newLine();
        $this->info('✅ Data Lens installation completed successfully!');
        $this->comment('📖 See https://padmission.github.io/data-lens/ for documentation');

        return self::SUCCESS;
    }

    protected function isFilamentInstalled(): bool
    {
        return class_exists(Filament::class);
    }

    protected function detectAndSelectPanels(): array
    {
        try {
            $panels = Filament::getPanels();
        } catch (Exception) {
            $panels = [];
        }

        if (empty($panels)) {
            $this->warn('⚠️  No Filament panels found.');

            if ($this->confirm('Would you like to create an admin panel now?', true)) {
                try {
                    $this->info('🎨 Creating Filament admin panel...');

                    Process::path(base_path())
                        ->tty()
                        ->run(['php', 'artisan', 'filament:install', '--panels'])
                        ->throw();

                    $this->info('✅ Admin panel created');

                    $this->comment('🔄 Restarting installation with fresh application state...');
                    $this->newLine();

                    // Re-execute the command in a new process to pick up the newly registered provider
                    Process::path(base_path())
                        ->tty()
                        ->run(['php', 'artisan', 'data-lens:install'])
                        ->throw();

                    // Exit this process since the new one will handle the rest
                    exit(0);
                } catch (Exception $e) {
                    $this->error('❌ Failed to create admin panel: ' . $e->getMessage());

                    return [];
                }
            } else {
                return [];
            }
        }

        $this->info('📋 Found ' . count($panels) . ' Filament panel(s):');

        foreach ($panels as $id => $panel) {
            $this->line("  • {$id} ({$panel->getPath()})");
        }

        $this->newLine();

        if (count($panels) === 1) {
            $panelId = array_key_first($panels);

            if ($this->confirm("Install Data Lens on the '{$panelId}' panel?", true)) {
                return [$panelId => $panels[$panelId]];
            }

            return [];
        }

        // Multiple panels - let user select
        $choices = [];
        foreach ($panels as $id => $panel) {
            $choices[] = "{$id} ({$panel->getPath()})";
        }

        $choices[] = 'All panels';

        $selected = $this->choice(
            'Which panel(s) would you like to install Data Lens on?',
            $choices,
            count($choices) - 1 // Default to "All panels"
        );

        if ($selected === 'All panels') {
            return $panels;
        }

        // Extract panel ID from selection
        $selectedId = explode(' ', $selected)[0];

        return [$selectedId => $panels[$selectedId]];
    }

    protected function publishPackageFiles(): void
    {
        $this->info('📄 Publishing package files...');

        // Publish migrations
        Artisan::call('vendor:publish', [
            '--tag' => 'data-lens-migrations',
            '--force' => $this->option('force'),
        ]);

        // Publish config
        Artisan::call('vendor:publish', [
            '--tag' => 'data-lens-config',
            '--force' => $this->option('force'),
        ]);

        $this->info('✅ Package files published');
    }

    protected function runMigrations(): void
    {
        if ($this->confirm('Run migrations now?', true)) {
            $this->info('🗃️  Running migrations...');

            Artisan::call('migrate');

            $this->info('✅ Migrations completed');
        } else {
            $this->warn('⚠️  Remember to run migrations later: php artisan migrate');
        }
    }

    protected function configureResourceSettings(): array
    {
        $this->info('⚙️  Resource Configuration');
        $this->comment('Configure how Data Lens appears in your Filament panel(s)');
        $this->newLine();

        $config = [];

        // URL Slug
        $config['slug'] = $this->ask('Resource URL slug', 'custom-reports');

        // Navigation registration
        $config['shouldRegisterNavigation'] = $this->confirm('Show in navigation menu?', true);

        if ($config['shouldRegisterNavigation']) {
            // Navigation sort
            $config['navigationSort'] = (int) $this->ask('Navigation sort order (lower numbers appear first)', '1');

            // Navigation label
            $config['navigationLabel'] = $this->ask('Navigation label', 'Custom Reports');

            // Navigation icon
            $config['navigationIcon'] = $this->ask('Navigation icon (Heroicon)', 'heroicon-o-chart-bar');

            // Navigation group configuration
            $config['navigationGroup'] = $this->configureNavigationGroup();

            // Cluster detection and selection
            $clusters = $this->detectExistingClusters();
            if ($clusters !== []) {
                $this->comment('💡 Found existing Filament clusters in your project:');
                foreach ($clusters as $clusterClass => $clusterName) {
                    $this->line("  • {$clusterName}");
                }
                $this->newLine();

                $clusterChoices = ['None'];
                $clusterMap = [];

                foreach ($clusters as $clusterClass => $clusterName) {
                    $clusterChoices[] = $clusterName;
                    $clusterMap[$clusterName] = $clusterClass;
                }

                $selectedCluster = $this->choice('Assign to a cluster?', $clusterChoices, 0);

                $config['cluster'] = $selectedCluster === 'None' ? null : $clusterMap[$selectedCluster];
            } else {
                $config['cluster'] = null;
            }
        }

        return $config;
    }

    protected function getDefaultConfiguration(): array
    {
        $this->info('✅ Using default configuration');
        $this->comment('Data Lens will be configured with sensible defaults:');
        $this->comment('  • URL slug: custom-reports');
        $this->comment('  • Navigation: Visible, sort order 1');
        $this->comment('  • Navigation label: Custom Reports');
        $this->comment('  • Navigation icon: heroicon-o-chart-bar');
        $this->comment('  • Navigation group: None (ungrouped)');
        $this->comment('  • API access: Disabled');
        $this->comment('  • Exports: Enabled (CSV, XLSX), default CSV');
        $this->comment('  • Scheduling: Disabled');
        $this->comment('  • Cluster: None');
        $this->newLine();

        return [
            // Resource settings
            'slug' => 'custom-reports',
            'shouldRegisterNavigation' => true,
            'navigationSort' => 1,
            'navigationLabel' => 'Custom Reports',
            'navigationIcon' => 'heroicon-o-chart-bar',
            'navigationGroup' => null, // No navigation group
            'cluster' => null,

            // API settings
            'apiEnabled' => false,
            'apiWhitelistedIps' => null,

            // Export settings
            'exportsEnabled' => true,
            'exportFormats' => ['csv', 'xlsx'],
            'defaultExportFormat' => 'csv',
            'useTimestampsInFilename' => true,

            // Scheduling settings (all use config defaults)
            'schedulingEnabled' => false,
        ];
    }

    protected function configureNavigationGroup(): ?string
    {
        // Get existing navigation groups
        $existingGroups = $this->detectExistingNavigationGroups();

        if ($existingGroups !== []) {
            $this->comment('💡 Found existing navigation groups in your project:');
            foreach ($existingGroups as $group) {
                $this->line("  • {$group}");
            }
            $this->newLine();

            $groupChoices = [
                'No navigation group',
                'Select existing group',
                'Create new group',
            ];

            $choice = $this->choice('Navigation group option:', $groupChoices, 0);

            switch ($choice) {
                case 'No navigation group':
                default:
                    return null;

                case 'Select existing group':
                    return $this->choice('Select navigation group:', $existingGroups);

                case 'Create new group':
                    $newGroup = $this->ask('Enter new navigation group name');

                    return $newGroup ?: null;
            }
        } else {
            // No existing groups found
            $groupChoices = [
                'No navigation group',
                'Create new group',
            ];

            $choice = $this->choice('Navigation group option:', $groupChoices, 0);

            switch ($choice) {
                case 'No navigation group':

                default:
                    return null;
                case 'Create new group':
                    $newGroup = $this->ask('Enter new navigation group name');

                    return $newGroup ?: null;
            }
        }
    }

    protected function detectExistingNavigationGroups(): array
    {
        $groups = [];

        try {
            // Try to get groups from all panels
            $panels = Filament::getPanels();

            foreach ($panels as $panel) {
                try {
                    $panelGroups = $panel->getNavigationGroups();

                    // Navigation groups can be strings or NavigationGroup objects
                    foreach ($panelGroups as $group) {
                        if (is_string($group)) {
                            $groups[] = $group;
                        } elseif (is_object($group) && method_exists($group, 'getLabel')) {
                            $groups[] = $group->getLabel();
                        }
                    }
                } catch (Exception) {
                    // Skip panels that can't provide navigation groups
                    continue;
                }
            }
        } catch (Exception) {
            // Filament not properly initialized or no panels
            return [];
        }

        return array_unique(array_filter($groups));
    }

    protected function configureApiAccess(): array
    {
        $this->info('🔌 API Configuration');
        $this->comment('Configure API access for custom reports');
        $this->newLine();

        $config = [];

        // API enabled
        $config['apiEnabled'] = $this->confirm('Enable API access for reports?', false);

        if ($config['apiEnabled']) {
            // IP Whitelist
            if ($this->confirm('Restrict API access to specific IP addresses?', false)) {
                $this->comment('💡 Enter IP addresses or CIDR ranges (e.g., 192.168.1.100 or 192.168.1.0/24)');
                $this->comment('Press Enter with empty value when done');

                $ips = [];
                while (true) {
                    $ip = $this->ask('IP address/range (or press Enter to finish)');
                    if (empty($ip)) {
                        break;
                    }
                    $ips[] = $ip;
                }

                $config['apiWhitelistedIps'] = $ips === [] ? null : $ips;
            } else {
                $config['apiWhitelistedIps'] = null;
            }
        }

        return $config;
    }

    protected function configureExports(): array
    {
        $this->info('📁 Export Configuration');
        $this->comment('Configure export functionality for reports');
        $this->newLine();

        $config = [];

        // Exports enabled
        $config['exportsEnabled'] = $this->confirm('Enable report exports?', true);

        if ($config['exportsEnabled']) {
            // Export formats
            $availableFormats = ['csv', 'xlsx'];
            $defaultFormats = ['csv', 'xlsx'];

            $this->comment('💡 Available export formats: ' . implode(', ', $availableFormats));
            $selectedFormats = [];

            foreach ($availableFormats as $format) {
                if ($this->confirm("Enable {$format} export?", in_array($format, $defaultFormats))) {
                    $selectedFormats[] = $format;
                }
            }

            $config['exportFormats'] = $selectedFormats === [] ? $defaultFormats : $selectedFormats;

            // Default export format
            if (count($config['exportFormats']) > 1) {
                $config['defaultExportFormat'] = $this->choice(
                    'Default export format',
                    $config['exportFormats'],
                    in_array('csv', $config['exportFormats']) ? 'csv' : $config['exportFormats'][0]
                );
            } else {
                $config['defaultExportFormat'] = $config['exportFormats'][0];
            }

            // Timestamps in filename
            $config['useTimestampsInFilename'] = $this->confirm('Include timestamps in export filenames?', true);
        }

        return $config;
    }

    protected function detectExistingClusters(): array
    {
        $clusters = [];

        try {
            // Get clusters from all panels using Filament facade
            $panels = Filament::getPanels();

            foreach ($panels as $panel) {
                try {
                    $clusteredComponents = $panel->getClusteredComponents();

                    foreach ($clusteredComponents as $clusterClass => $components) {
                        // Store both the full class name and simple name for display
                        $clusterName = class_basename($clusterClass);
                        $clusters[$clusterClass] = $clusterName;
                    }
                } catch (Exception) {
                    // Skip panels that can't provide clustered components
                    continue;
                }
            }
        } catch (Exception) {
            // Filament not properly initialized, fallback to file system search
            return $this->detectClustersFromFilesystem();
        }

        return $clusters;
    }

    protected function detectClustersFromFilesystem(): array
    {
        $clusters = [];

        // Search for cluster classes in the app directory as fallback
        $clusterFiles = $this->files->glob(app_path('Filament/Clusters/**/*.php'));
        $clusterFiles = array_merge($clusterFiles, $this->files->glob(app_path('Filament/**/Clusters/*.php')));

        foreach ($clusterFiles as $file) {
            $content = $this->files->get($file);

            // Extract class name from file
            if (preg_match('/class\s+(\w+)\s+extends.*Cluster/', $content, $matches)) {
                $clusters[] = $matches[1];
            }
        }

        return array_unique($clusters);
    }

    protected function registerPluginWithPanels(array $panels, array $resourceConfig): void
    {
        $this->info('🔧 Registering Data Lens plugin...');

        foreach (array_keys($panels) as $panelId) {
            $this->registerPluginWithPanel($panelId, $resourceConfig);
        }

        $this->info('✅ Plugin registration completed');
    }

    protected function registerPluginWithPanel(string $panelId, array $resourceConfig = []): void
    {
        $providerPath = $this->findPanelProvider($panelId);

        if (in_array($providerPath, [null, '', '0'], true)) {
            $this->warn("⚠️  Could not find provider for panel '{$panelId}'. Please register manually.");
            $this->showManualRegistrationInstructions($panelId, $resourceConfig);

            return;
        }

        $this->updatePanelProvider($providerPath, $resourceConfig);
    }

    protected function findPanelProvider(string $panelId): ?string
    {
        // Common panel provider locations
        $possiblePaths = [
            app_path("Providers/{$panelId}PanelProvider.php"),
            app_path('Providers/' . Str::studly($panelId) . 'PanelProvider.php'),
            app_path("Providers/Filament/{$panelId}PanelProvider.php"),
            app_path('Providers/Filament/' . Str::studly($panelId) . 'PanelProvider.php'),
        ];

        if ($panelId === 'admin') {
            $possiblePaths[] = app_path('Providers/AdminPanelProvider.php');
        }

        foreach ($possiblePaths as $path) {
            if ($this->files->exists($path)) {
                return $path;
            }
        }

        // Search in all provider files
        $providerFiles = $this->files->glob(app_path('Providers/**/*Provider.php'));

        foreach ($providerFiles as $file) {
            $content = $this->files->get($file);

            if (str_contains($content, "->id('{$panelId}')") ||
                str_contains($content, "\"{$panelId}\"")) {
                return $file;
            }
        }

        return null;
    }

    protected function updatePanelProvider(string $providerPath, array $resourceConfig = []): void
    {
        $content = $this->files->get($providerPath);

        // Check if plugin is already registered
        if (str_contains($content, 'DataLensPlugin::make()') ||
            str_contains($content, 'DataLens\\DataLensPlugin')) {
            $this->line('  • Plugin already registered in ' . basename($providerPath));

            return;
        }

        // Add use statements after namespace
        if (! str_contains($content, 'use Padmission\DataLens\DataLensPlugin;')) {
            // Find the namespace line and add use statement after it
            if (preg_match('/^namespace\s+[^;]+;/m', $content, $matches, PREG_OFFSET_CAPTURE)) {
                $namespaceEndPos = $matches[0][1] + strlen($matches[0][0]);
                $content = substr_replace($content, "\n\nuse Padmission\DataLens\DataLensPlugin;", $namespaceEndPos, 0);
            } else {
                // Fallback: add after opening PHP tag if no namespace found
                $content = str_replace(
                    '<?php',
                    "<?php\n\nuse Padmission\DataLens\DataLensPlugin;",
                    $content
                );
            }
        }

        // Add cluster use statement if needed
        if (! empty($resourceConfig['cluster'])) {
            $clusterUse = "use {$resourceConfig['cluster']};";
            if (! str_contains($content, $clusterUse)) {
                // Add after the DataLens use statement
                $content = str_replace(
                    'use Padmission\DataLens\DataLensPlugin;',
                    "use Padmission\DataLens\DataLensPlugin;\n{$clusterUse}",
                    $content
                );
            }
        }

        // Build plugin registration with configuration
        $pluginCode = $this->buildPluginRegistrationCode($resourceConfig);

        // Find the plugins array and add our plugin
        $pattern = '/->plugins\(\s*\[\s*(.*?)\s*\]\s*\)/s';

        if (preg_match($pattern, $content, $matches)) {
            // Plugins array exists, add our plugin
            $existingPlugins = trim($matches[1]);
            $newPlugins = $existingPlugins !== '' && $existingPlugins !== '0'
                ? $existingPlugins . ",\n            {$pluginCode},"
                : "{$pluginCode},";

            $content = preg_replace(
                $pattern,
                "->plugins([\n            {$newPlugins}\n        ])",
                $content
            );
        } else {
            // No plugins array, add one after ->id() method
            $pattern = '/(\->id\([^)]+\)\s*)/';
            $content = preg_replace(
                $pattern,
                "$1\n        ->plugins([\n            {$pluginCode},\n        ])",
                $content,
                1
            );
        }

        $this->files->put($providerPath, $content);
        $this->line('  • Plugin registered in ' . basename($providerPath));
    }

    protected function buildPluginRegistrationCode(array $config): string
    {
        $code = 'DataLensPlugin::make()';
        $hasCustomMethods = false;

        if (! empty($config['slug']) && $config['slug'] !== 'custom-reports') {
            $code .= "\n                ->slug('{$config['slug']}')";
            $hasCustomMethods = true;
        }

        if (isset($config['shouldRegisterNavigation']) && ! $config['shouldRegisterNavigation']) {
            $code .= "\n                ->shouldRegisterNavigation(false)";
            $hasCustomMethods = true;
        }

        if (! empty($config['navigationSort']) && $config['navigationSort'] !== 1) {
            $code .= "\n                ->navigationSort({$config['navigationSort']})";
            $hasCustomMethods = true;
        }

        if (! empty($config['navigationLabel']) && $config['navigationLabel'] !== 'Custom Reports') {
            $code .= "\n                ->navigationLabel('{$config['navigationLabel']}')";
            $hasCustomMethods = true;
        }

        if (! empty($config['navigationIcon']) && $config['navigationIcon'] !== 'heroicon-o-chart-bar') {
            $code .= "\n                ->navigationIcon('{$config['navigationIcon']}')";
            $hasCustomMethods = true;
        }

        // Handle navigation group configuration
        if (isset($config['navigationGroup']) && $config['navigationGroup'] !== null) {
            $code .= "\n                ->navigationGroup('{$config['navigationGroup']}')";
            $hasCustomMethods = true;
        }
        // If navigationGroup is null, don't add anything (default is no navigation group)

        if (! empty($config['cluster'])) {
            $clusterClass = class_basename($config['cluster']);
            $code .= "\n                ->cluster({$clusterClass}::class)";
            $hasCustomMethods = true;
        }

        if (isset($config['apiEnabled']) && $config['apiEnabled']) {
            $code .= "\n                ->apiEnabled()";
            $hasCustomMethods = true;
        }

        if (! empty($config['apiWhitelistedIps'])) {
            $ipsString = "['" . implode("', '", $config['apiWhitelistedIps']) . "']";
            $code .= "\n                ->apiWhitelistedIps({$ipsString})";
            $hasCustomMethods = true;
        }

        if (isset($config['exportsEnabled']) && ! $config['exportsEnabled']) {
            $code .= "\n                ->exportsEnabled(false)";
            $hasCustomMethods = true;
        }

        if (! empty($config['exportFormats']) && $config['exportFormats'] !== ['csv', 'xlsx']) {
            $formatsString = "['" . implode("', '", $config['exportFormats']) . "']";
            $code .= "\n                ->exportFormats({$formatsString})";
            $hasCustomMethods = true;
        }

        if (! empty($config['defaultExportFormat']) && $config['defaultExportFormat'] !== 'csv') {
            $code .= "\n                ->defaultExportFormat('{$config['defaultExportFormat']}')";
            $hasCustomMethods = true;
        }

        if (isset($config['useTimestampsInFilename']) && ! $config['useTimestampsInFilename']) {
            $code .= "\n                ->useTimestampsInFilename(false)";
            $hasCustomMethods = true;
        }

        // If no custom methods were added, return just the basic call on a single line
        if (! $hasCustomMethods) {
            return 'DataLensPlugin::make()';
        }

        return $code;
    }

    protected function showManualRegistrationInstructions(string $panelId, array $resourceConfig = []): void
    {
        $this->newLine();
        $this->comment("📝 Manual registration required for panel '{$panelId}':");
        $this->comment('Add this to your panel provider:');
        $this->newLine();
        $this->line('use Padmission\DataLens\DataLensPlugin;');
        $this->newLine();
        $this->line('->plugins([');

        $pluginCode = $this->buildPluginRegistrationCode($resourceConfig);
        $lines = explode("\n", $pluginCode);
        foreach ($lines as $line) {
            $this->line('    ' . $line);
        }

        $this->line('])');
        $this->newLine();
    }

    protected function offerPolicyGeneration(): void
    {
        $this->newLine();
        $this->info('🔐 Security Configuration');
        $this->comment('Data Lens uses its built-in policy by default: users see reports they created or that were shared with them.');
        $this->comment('Generate your own CustomReportPolicy only if you need different rules. It replaces the built-in policy.');
        $this->newLine();

        $this->warnAboutAllowAllPolicy();

        if ($this->confirm('Generate a CustomReportPolicy to customize access?', false)) {
            $this->generatePolicy();
        } else {
            $this->comment('💡 Using the built-in policy. To customize later:');
            $this->comment('   php artisan make:policy CustomReportPolicy --model=CustomReport');
            $this->comment('   See the README for the recommended policy implementation');
        }
    }

    /**
     * Earlier versions of this command generated a policy whose view() returned true,
     * which let any panel user open any report. Flag it so the host can replace it.
     */
    protected function warnAboutAllowAllPolicy(): void
    {
        $policyPath = app_path('Policies/CustomReportPolicy.php');

        if (! $this->files->exists($policyPath)) {
            return;
        }

        $contents = $this->files->get($policyPath);

        if (! preg_match('/function\s+view\s*\([^)]*\)\s*(?::\s*bool\s*)?\{\s*return\s+true\s*;\s*\}/', $contents)) {
            return;
        }

        $this->warn('⚠️  app/Policies/CustomReportPolicy.php lets every user view every report (view() returns true).');
        $this->warn('   Earlier versions of this installer generated it. Replace it with your own rules, regenerate it below, or delete it to use the built-in policy.');
        $this->newLine();
    }

    protected function generatePolicy(): void
    {
        $policyPath = app_path('Policies/CustomReportPolicy.php');

        if ($this->files->exists($policyPath) && ! $this->option('force') && ! $this->confirm('CustomReportPolicy already exists. Overwrite?', false)) {
            $this->comment('Policy generation skipped');

            return;
        }

        // Ensure the Policies directory exists
        $policiesDir = app_path('Policies');
        if (! $this->files->exists($policiesDir)) {
            $this->files->makeDirectory($policiesDir, 0755, true);
        }

        // Generate the policy content
        $policyContent = $this->getPolicyContent();

        // Write the policy file
        $this->files->put($policyPath, $policyContent);

        $this->info('✅ CustomReportPolicy created at app/Policies/CustomReportPolicy.php');

        // Check if policy is registered in AuthServiceProvider
        $this->checkAndUpdateAuthServiceProvider();
    }

    protected function getPolicyContent(): string
    {
        return <<<'PHP'
<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Padmission\DataLens\Models\CustomReport;

/**
 * Registering this class replaces Data Lens's built-in policy. It starts with the
 * same rules: users can view, export and manage schedules and API access for reports
 * they created or that were shared with them, and only the creator can edit, delete
 * or share.
 *
 * Returning true from a record-level ability lets every panel user do that to every
 * report, so scope any rule you widen.
 */
class CustomReportPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CustomReport $customReport): bool
    {
        return $customReport->isAccessibleBy($user);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, CustomReport $customReport): bool
    {
        return $this->isCreator($user, $customReport);
    }

    public function delete(User $user, CustomReport $customReport): bool
    {
        return $this->isCreator($user, $customReport);
    }

    public function share(User $user, CustomReport $customReport): bool
    {
        return $this->isCreator($user, $customReport);
    }

    public function schedule(User $user, CustomReport $customReport): bool
    {
        return $this->isCreator($user, $customReport);
    }

    public function manageApi(User $user, CustomReport $customReport): bool
    {
        return $this->update($user, $customReport);
    }

    public function manageSchedules(User $user, CustomReport $customReport): bool
    {
        return $this->schedule($user, $customReport);
    }

    public function export(User $user, CustomReport $customReport): bool
    {
        return $this->view($user, $customReport);
    }

    private function isCreator(User $user, CustomReport $customReport): bool
    {
        return $customReport->creator_id !== null
            && $customReport->creator_id === $user->getKey();
    }
}
PHP;
    }

    protected function checkAndUpdateAuthServiceProvider(): void
    {
        $authServiceProviderPath = app_path('Providers/AuthServiceProvider.php');

        if (! $this->files->exists($authServiceProviderPath)) {
            $this->warn('⚠️  AuthServiceProvider not found. Please register the policy manually.');
            $this->showManualPolicyRegistration();

            return;
        }

        $content = $this->files->get($authServiceProviderPath);

        // Check if policy is already registered
        if (str_contains($content, 'CustomReportPolicy::class') || str_contains($content, 'CustomReport::class')) {
            $this->comment('Policy appears to already be registered in AuthServiceProvider');

            return;
        }

        // Add use statements if needed
        $needsCustomReportImport = ! str_contains($content, 'use Padmission\DataLens\Models\CustomReport;');
        $needsPolicyImport = ! str_contains($content, 'use App\Policies\CustomReportPolicy;');

        if ($needsCustomReportImport || $needsPolicyImport) {
            // Find the namespace line and add use statements after existing use statements
            $useStatements = [];
            if ($needsCustomReportImport) {
                $useStatements[] = 'use Padmission\DataLens\Models\CustomReport;';
            }
            if ($needsPolicyImport) {
                $useStatements[] = 'use App\Policies\CustomReportPolicy;';
            }

            // Find the last use statement and add our imports after it
            if (preg_match_all('/^use\s+[^;]+;/m', $content, $matches, PREG_OFFSET_CAPTURE)) {
                $lastUseStatement = end($matches[0]);
                $insertPosition = $lastUseStatement[1] + strlen($lastUseStatement[0]);
                $content = substr_replace($content, "\n" . implode("\n", $useStatements), $insertPosition, 0);
            }
        }

        // Add policy to the $policies array
        $policyMapping = '        CustomReport::class => CustomReportPolicy::class,';

        // Find the $policies array and add our mapping
        $pattern = '/protected\s+\$policies\s*=\s*\[\s*(.*?)\s*\];/s';

        if (preg_match($pattern, $content, $matches)) {
            $existingPolicies = trim($matches[1]);
            $newPolicies = $existingPolicies !== '' && $existingPolicies !== '0'
                ? $existingPolicies . "\n{$policyMapping}"
                : "\n{$policyMapping}\n    ";

            $content = preg_replace(
                $pattern,
                "protected \$policies = [{$newPolicies}];",
                $content
            );

            $this->files->put($authServiceProviderPath, $content);
            $this->info('✅ Policy registered in AuthServiceProvider');
        } else {
            $this->warn('⚠️  Could not find $policies array in AuthServiceProvider. Please register manually.');
            $this->showManualPolicyRegistration();
        }
    }

    protected function showManualPolicyRegistration(): void
    {
        $this->newLine();
        $this->comment('📝 Manual policy registration required:');
        $this->comment('Add these imports to app/Providers/AuthServiceProvider.php:');
        $this->newLine();
        $this->line('use Padmission\DataLens\Models\CustomReport;');
        $this->line('use App\Policies\CustomReportPolicy;');
        $this->newLine();
        $this->comment('Add this to the $policies array:');
        $this->line('CustomReport::class => CustomReportPolicy::class,');
        $this->newLine();
    }

    protected function suggestAdditionalConfiguration(): void
    {
        $this->newLine();
        $this->info('🔧 Optional Configuration:');

        if ($this->confirm('Scan for sensitive columns to exclude from reports?', true)) {
            Artisan::call('data-lens:suggest-excluded-columns', [
                '--format' => 'config',
            ]);
        }

        if ($this->confirm('Set up report scheduling (requires cron job)?')) {
            $this->showSchedulingInstructions();
        }

    }

    protected function configureScheduling(): array
    {
        $this->info('📅 Scheduling Configuration');
        $this->comment('Configure report scheduling functionality');
        $this->newLine();

        $config = [];

        // Scheduling enabled
        $config['schedulingEnabled'] = $this->confirm('Enable report scheduling?', false);

        if ($config['schedulingEnabled']) {
            $this->comment('💡 Report scheduling requires a cron job to be configured.');
            $this->comment('You will need to add the following to your crontab:');
            $this->line('* * * * * cd ' . base_path() . ' && php artisan schedule:run >> /dev/null 2>&1');
            $this->newLine();
        }

        return $config;
    }

    protected function showSchedulingInstructions(): void
    {
        $this->newLine();
        $this->comment('📅 To enable report scheduling:');
        $this->newLine();
        $this->comment('1. Add this to your crontab:');
        $this->line('* * * * * cd ' . base_path() . ' && php artisan schedule:run >> /dev/null 2>&1');
        $this->newLine();

        if (version_compare(app()->version(), '11.0', '>=')) {
            $this->comment('2. Add this to routes/console.php:');
            $this->newLine();
            $this->line("use Illuminate\Support\Facades\Schedule;");
            $this->newLine();
            $this->line("Schedule::command('data-lens:check-scheduled-reports')->everyMinute();");
        } else {
            $this->comment('2. Add this to app/Console/Kernel.php in the schedule() method:');
            $this->line("\$schedule->command('data-lens:check-scheduled-reports')->everyMinute();");
        }

        $this->newLine();
    }

    protected function installTableRepeater(): void
    {
        $this->info('📦 Installing Filament Table Repeater...');

        try {
            $this->setupCustomTheme();
        } catch (Exception $e) {
            $this->error('❌ Failed to install Table Repeater: ' . $e->getMessage());

            throw $e;
        }
    }

    protected function setupCustomTheme(): void
    {
        $this->info('🎨 Setting up custom theme...');

        // Check if theme already exists
        $themeExists = $this->files->exists(resource_path('css/filament/admin/theme.css')) ||
                      $this->files->exists(resource_path('css/filament/admin'));

        if (! $themeExists) {
            $this->comment('Creating custom Filament theme...');

            // Create theme using Filament command
            Process::path(base_path())
                ->run(['php', 'artisan', 'make:filament-theme'])
                ->throw();

            $this->info('✅ Custom theme created');
        } else {
            $this->comment('Custom theme already exists');
        }

        // Update theme CSS file to include table repeater styles
        $this->updateThemeCss();

        // Update tailwind config
        $this->updateTailwindConfig();

        // Build assets
        $this->buildAssets();
    }

    protected function updateThemeCss(): void
    {
        $themeCssPath = resource_path('css/filament/admin/theme.css');

        if (! $this->files->exists($themeCssPath)) {
            $this->warn('⚠️  Theme CSS file not found, skipping CSS import');

            return;
        }

        $content = $this->files->get($themeCssPath);

        // Check if already imported
        if (str_contains($content, 'filament-table-repeater/resources/css/plugin.css')) {
            $this->comment('Table repeater styles already imported');

            return;
        }

        // Add import after existing imports
        $import = "@import '../../../../vendor/awcodes/filament-table-repeater/resources/css/plugin.css';";

        if (str_contains($content, '@import')) {
            // Add after existing imports
            $content = preg_replace('/(@import[^;]+;)(\s*)/', "$1\n$import$2", $content, 1);
        } else {
            // Add at the beginning
            $content = $import . "\n\n" . $content;
        }

        $this->files->put($themeCssPath, $content);
        $this->info('✅ Added table repeater styles to theme');
    }

    protected function updateTailwindConfig(): void
    {
        // Find all panel-specific tailwind configs
        $panelConfigPaths = [];

        // Check for panel-specific configs in resources/css/filament/*/tailwind.config.js
        $filamentCssPath = resource_path('css/filament');
        if ($this->files->exists($filamentCssPath)) {
            $panelDirs = $this->files->directories($filamentCssPath);
            foreach ($panelDirs as $panelDir) {
                $configPath = $panelDir . '/tailwind.config.js';
                if ($this->files->exists($configPath)) {
                    $panelConfigPaths[] = $configPath;
                }
            }
        }

        // Fallback to main tailwind config if no panel configs found
        if ($panelConfigPaths === []) {
            $mainConfigPath = base_path('tailwind.config.js');
            if ($this->files->exists($mainConfigPath)) {
                $panelConfigPaths[] = $mainConfigPath;
            }
        }

        if ($panelConfigPaths === []) {
            $this->warn('⚠️  No Tailwind config files found, skipping content path update');

            return;
        }

        foreach ($panelConfigPaths as $tailwindConfigPath) {
            $this->updateSingleTailwindConfig($tailwindConfigPath);
        }
    }

    protected function updateSingleTailwindConfig(string $tailwindConfigPath): void
    {
        $content = $this->files->get($tailwindConfigPath);

        // Check if already added
        if (str_contains($content, 'filament-table-repeater/resources')) {
            $this->comment('Table repeater content path already added to ' . basename(dirname($tailwindConfigPath)));

            return;
        }

        // Add to content array
        $contentPath = "'./vendor/awcodes/filament-table-repeater/resources/**/*.blade.php',";

        // Find the content array and add our path
        if (preg_match('/content:\s*\[(.*?)\]/s', $content, $matches)) {
            $existingContent = trim($matches[1]);
            $newContent = $existingContent !== '' && $existingContent !== '0' ? $existingContent . "\n        " . $contentPath : '        ' . $contentPath;

            $content = preg_replace(
                '/content:\s*\[(.*?)\]/s',
                "content: [\n        $newContent\n    ]",
                $content
            );

            $this->files->put($tailwindConfigPath, $content);
            $this->info('✅ Added table repeater to Tailwind content paths in ' . basename(dirname($tailwindConfigPath)));
        } else {
            $this->warn('⚠️  Could not find content array in ' . basename($tailwindConfigPath));
        }
    }

    protected function buildAssets(): void
    {
        $this->info('🔨 Building assets...');

        try {
            // Install npm dependencies
            $this->comment('Installing npm dependencies...');
            Process::path(base_path())
                ->run(['npm', 'install'])
                ->throw();

            // Build assets
            $this->comment('Building CSS and JS assets...');
            Process::path(base_path())
                ->run(['npm', 'run', 'build'])
                ->throw();

            $this->info('✅ Assets built successfully');
        } catch (Exception $e) {
            $this->warn('⚠️  Asset build failed, you may need to run "npm install && npm run build" manually');
            $this->warn('Error: ' . $e->getMessage());
        }
    }
}
