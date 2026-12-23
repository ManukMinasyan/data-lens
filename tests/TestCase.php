<?php

namespace Padmission\DataLens\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Panel;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\Concerns\InteractsWithViews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\Concerns\InteractsWithPest;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\DataLensServiceProvider;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\TestPanelProvider;
use PDO;
use Relaticle\CustomFields\CustomFieldsServiceProvider;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelData\Normalizers\ArrayableNormalizer;
use Spatie\LaravelData\Normalizers\ArrayNormalizer;
use Spatie\LaravelData\Normalizers\JsonNormalizer;
use Spatie\LaravelData\Normalizers\ModelNormalizer;
use Spatie\LaravelData\Normalizers\ObjectNormalizer;

use function Orchestra\Testbench\load_migration_paths;

#[WithMigration]
class TestCase extends \Orchestra\Testbench\TestCase
{
    use InteractsWithPest;
    use InteractsWithViews;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName): string => match (true) {
                str_contains($modelName, 'Padmission\\DataLens\\Tests\\Fixtures\\Models\\') => 'Padmission\\DataLens\\Tests\\Database\\Factories\\' . class_basename($modelName) . 'Factory',
                str_contains($modelName, 'Padmission\\DataLens\\Models\\') => 'Padmission\\DataLens\\Tests\\Database\\Factories\\' . class_basename($modelName) . 'Factory',
                default => 'Padmission\\DataLens\\Database\\Factories\\' . class_basename($modelName) . 'Factory'
            }
        );

        $this->createTestUser();
    }

    protected function createTestUser(): User
    {
        $user = User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        $this->actingAs($user);

        return $user;
    }

    protected function getPackageProviders($app): array
    {
        $providers = [
            LivewireServiceProvider::class,
            FilamentServiceProvider::class,
            FormsServiceProvider::class,
            TablesServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            WidgetsServiceProvider::class,
            NotificationsServiceProvider::class,
            InfolistsServiceProvider::class,
            SchemasServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeIconsServiceProvider::class,
            LaravelDataServiceProvider::class,

            DataLensServiceProvider::class,
            TestPanelProvider::class,
        ];

        // Optional integration: only registered when the package is installed,
        // so the suite still runs for consumers without it.
        if (class_exists(CustomFieldsServiceProvider::class)) {
            array_splice($providers, array_search(DataLensServiceProvider::class, $providers, true), 0, [
                CustomFieldsServiceProvider::class,
            ]);
        }

        if (class_exists(BladeCaptureDirectiveServiceProvider::class)) {
            $providers[] = BladeCaptureDirectiveServiceProvider::class;
        }

        sort($providers);

        return $providers;
    }

    protected function defineEnvironment($app): void
    {
        config()->set('database.default', 'testing');
        config()->set('database.connections.testing', [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_TEST_DATABASE', 'data_lens_test'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ]);

        config()->set('app.key', 'base64:' . base64_encode('12345678901234567890123456789012'));

        // Configure spatie/laravel-data
        config()->set('data.validation_strategy', 'disabled');
        config()->set('data.cast_objects', true);
        config()->set('data.max_transformation_depth', 10);
        config()->set('data.throw_when_max_transformation_depth_reached', true);
        config()->set('data.transformers', []);
        config()->set('data.casts', []);
        config()->set('data.normalizers', [
            ModelNormalizer::class,
            ArrayableNormalizer::class,
            ObjectNormalizer::class,
            ArrayNormalizer::class,
            JsonNormalizer::class,
        ]);
        config()->set('data.rule_inferrers', []);
        config()->set('data.date_format', 'Y-m-d H:i:s');
        config()->set('data.date_timezone');
        config()->set('data.throw_when_max_transformation_depth_reached', true);
        config()->set('data.max_transformation_depth', 512);
        config()->set('data.wrap');

        config()->set('data-lens.user_model', User::class);
        config()->set('data-lens.table_names.custom_reports', 'custom_reports');
        config()->set('data-lens.table_names.custom_report_user', 'custom_report_user');
        config()->set('data-lens.table_names.custom_report_schedules', 'custom_report_schedules');
        config()->set('data-lens.table_names.custom_report_schedule_history', 'custom_report_schedule_history');
        config()->set('data-lens.table_names.custom_report_schedule_recipients', 'custom_report_schedule_recipients');
        config()->set('data-lens.column_names.tenant_foreign_key', 'tenant_id');
        config()->set('data-lens.tenant_aware', false);

        // Configure Excel export
        config()->set('excel.temporary_files.local_path', storage_path('app/laravel-excel'));

        // Configure auth for testing
        config()->set('auth.providers.users.model', User::class);

        Filament::registerPanel(
            fn (): Panel => Panel::make()
                ->default()
                ->id('test')
                ->path('test')
                ->plugin(DataLensPlugin::make()),
        );
    }

    protected function defineDatabaseMigrations(): void
    {
        // Registers the paths for RefreshDatabase's single migrate:fresh. Testbench's
        // loadMigrationsFrom() migrates and rolls back around every test after the first.
        load_migration_paths($this->app, array_filter([
            __DIR__ . '/../database/migrations',
            __DIR__ . '/../vendor/relaticle/custom-fields/database/migrations',
            __DIR__ . '/database/migrations',
        ], is_dir(...)));
    }

    protected function configurePluginForTest(?array $whitelistedIps): void
    {
        // Set the config value - the Utils class will prioritize config in testing environment
        config(['data-lens.api.ip_whitelist' => $whitelistedIps]);
    }
}
