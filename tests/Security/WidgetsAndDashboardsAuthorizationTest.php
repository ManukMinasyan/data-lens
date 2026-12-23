<?php

declare(strict_types=1);

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\ReportInspector;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Resources\CustomReportResource\Components\ApiAccessComponent;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Support\WidgetAuthorization;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;
use Padmission\DataLens\Widgets\ChartWidget;
use Padmission\DataLens\Widgets\CustomDashboards\Concerns\LoadsDataLensConfiguration;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensChartWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensStatsWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensSummaryTableWidget;
use Padmission\DataLens\Widgets\StatsOverviewWidget;
use Padmission\DataLens\Widgets\SummaryWidget;

require_once __DIR__ . '/../Support/custom-dashboards-plugin-stubs.php';

uses(TestCase::class);

function dashboardPickerHelper(): object
{
    return new class
    {
        use LoadsDataLensConfiguration;

        public static function reports(bool $requireSummaries = false): Select
        {
            return self::getReportSelectField($requireSummaries);
        }

        public static function summaries(): Select
        {
            return self::getSummarySelectField();
        }
    };
}

function resolveSelectOptions(Select $select, array $state = []): array
{
    $options = (new ReflectionProperty($select, 'options'))->getValue($select);

    $get = Mockery::mock(Get::class);
    $get->shouldReceive('__invoke')->andReturnUsing(fn (string $path = '') => $state[$path] ?? null);

    return $options($get);
}

describe('Widgets, Dashboards, Builder, & API Authorization Hardening', function () {
    test('widget Livewire identifier and config properties are Locked', function () {
        foreach ([ChartWidget::class, StatsOverviewWidget::class] as $widgetClass) {
            foreach (['summaryId', 'widgetId', 'widgetConfig', 'widgetColumnSpan'] as $prop) {
                $attrs = (new ReflectionProperty($widgetClass, $prop))->getAttributes(Locked::class);
                expect($attrs)->not->toBeEmpty("{$widgetClass}::\${$prop} must have #[Locked]");
            }
        }

        foreach (['summaryId', 'widgetId', 'widgetConfig'] as $prop) {
            $attrs = (new ReflectionProperty(SummaryWidget::class, $prop))->getAttributes(Locked::class);
            expect($attrs)->not->toBeEmpty("SummaryWidget::\${$prop} must have #[Locked]");
        }

        foreach (['summaryRecord', 'summaryId'] as $prop) {
            $attrs = (new ReflectionProperty(SummaryRelationManager::class, $prop))->getAttributes(Locked::class);
            expect($attrs)->not->toBeEmpty("SummaryRelationManager::\${$prop} must have #[Locked]");
        }
    });

    test('widgets refuse unauthenticated guests and unauthorized users', function () {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        $report = CustomReport::factory()->create([
            'creator_id' => $owner->id,
            'data_model' => User::class,
        ]);
        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $report->id,
            'name' => 'Private Summary',
        ]);

        // Guest cannot view
        expect(WidgetAuthorization::canViewReport($report))->toBeFalse()
            ->and(WidgetAuthorization::canViewSummary($summary))->toBeFalse();

        // Stranger cannot view
        $this->actingAs($stranger);

        expect(WidgetAuthorization::canViewReport($report))->toBeFalse()
            ->and(WidgetAuthorization::canViewSummary($summary))->toBeFalse();

        $chart = app(ChartWidget::class);
        $chart->summaryId = $summary->id;
        expect((new ReflectionMethod($chart, 'getSummary'))->invoke($chart))->toBeNull();

        $reportWidget = app(DataLensReportTableWidget::class);
        $reportWidget->reportId = $report->id;
        expect((new ReflectionMethod($reportWidget, 'getReport'))->invoke($reportWidget))->toBeNull();

        $summaryWidget = app(DataLensSummaryTableWidget::class);
        $summaryWidget->summaryId = $summary->id;
        expect($summaryWidget->getHeading())->toBeNull()
            ->and($summaryWidget->getTableData())->toBeEmpty();

        // Owner CAN view
        $this->actingAs($owner);
        expect(WidgetAuthorization::canViewReport($report))->toBeTrue()
            ->and(WidgetAuthorization::canViewSummary($summary))->toBeTrue()
            ->and((new ReflectionMethod($reportWidget, 'getReport'))->invoke($reportWidget)?->id)->toBe($report->id);
    });

    test('widgets fall back to report access when the host policy has no view method', function (): void {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $owner->id,
            'data_model' => User::class,
        ]);

        Gate::policy(CustomReport::class, PolicyWithoutViewMethod::class);

        $this->actingAs($owner);
        expect(WidgetAuthorization::canViewReport($report))->toBeTrue();

        $this->actingAs($stranger);
        expect(WidgetAuthorization::canViewReport($report))->toBeFalse();
    });

    test('custom dashboard pickers only list reports and summaries the user can view in current tenant', function () {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $userA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $otherA = User::factory()->create(['tenant_id' => $tenantA->id]);
        $userB = User::factory()->create(['tenant_id' => $tenantB->id]);

        $ownReport = CustomReport::factory()->create([
            'name' => 'Own Report',
            'creator_id' => $userA->id,
            'tenant_id' => $tenantA->id,
            'data_model' => User::class,
        ]);
        $privateReportA = CustomReport::factory()->create([
            'name' => 'Other Private Report',
            'creator_id' => $otherA->id,
            'tenant_id' => $tenantA->id,
            'data_model' => User::class,
        ]);
        $tenantBReport = CustomReport::factory()->create([
            'name' => 'Tenant B Report',
            'creator_id' => $userB->id,
            'tenant_id' => $tenantB->id,
            'data_model' => User::class,
        ]);

        $ownSummary = CustomReportSummary::factory()->create(['custom_report_id' => $ownReport->id, 'name' => 'Own Summary']);
        $privateSummary = CustomReportSummary::factory()->create(['custom_report_id' => $privateReportA->id, 'name' => 'Private Summary']);

        $this->actingAs($userA);
        Context::add('tenant_id', $tenantA->id);

        try {
            $reportOptions = resolveSelectOptions(dashboardPickerHelper()::reports(false));

            expect($reportOptions)->toHaveKey($ownReport->id)
                ->not->toHaveKey($privateReportA->id)
                ->not->toHaveKey($tenantBReport->id);

            expect(resolveSelectOptions(dashboardPickerHelper()::summaries(), ['custom_report_id' => $ownReport->id]))
                ->toHaveKey($ownSummary->id)
                ->and(resolveSelectOptions(dashboardPickerHelper()::summaries(), ['custom_report_id' => $privateReportA->id]))
                ->toBe([])
                ->and($privateSummary->exists)->toBeTrue();
        } finally {
            Context::forget('tenant_id');
        }
    });

    test('loadDataLensConfiguration refuses unauthorized dashboard widget configurations', function () {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        $report = CustomReport::factory()->create([
            'creator_id' => $owner->id,
            'data_model' => User::class,
        ]);
        $summary = CustomReportSummary::factory()->create([
            'custom_report_id' => $report->id,
            'widget_configurations' => [[
                'id' => 'w1',
                'title' => 'Secret Chart',
                'type' => WidgetType::CHART->value,
                'placement' => 'report_header',
                'configuration' => [],
                'styling' => [],
                'sort_order' => 0,
                'is_active' => true,
            ]],
        ]);

        $config = new DataLensDashboardWidgetConfiguration([
            'custom_report_id' => $report->id,
            'summary_id' => $summary->id,
            'widget_id' => 'w1',
        ]);
        $config->setRelation('summary', $summary);

        $placement = (new class extends Model {})->setRelation('configuration', $config);

        $this->actingAs($stranger);

        foreach ([DataLensChartWidget::class, DataLensStatsWidget::class] as $widgetClass) {
            $widget = app($widgetClass);
            $widget->dashboardWidget = $placement;
            $widget->mount();

            expect($widget->summaryId)->toBeNull()
                ->and($widget->widgetId)->toBeNull()
                ->and($widget->widgetConfig)->toBe([]);
        }
    });

    test('ReportWriter::workingCopyFor respects view policy denial even on shared report', function () {
        $owner = User::factory()->create();
        $recipient = User::factory()->create();

        $original = CustomReport::factory()->create([
            'creator_id' => $owner->id,
            'data_model' => User::class,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);
        $original->users()->attach($recipient->id);

        $denyPolicy = new class
        {
            public function view(): bool
            {
                return false;
            }
        };

        Gate::policy(CustomReport::class, $denyPolicy::class);

        expect(fn () => app(ReportWriter::class)->workingCopyFor($original, $recipient))
            ->toThrow(AuthorizationException::class);
    });

    test('ReportInspector::describe refuses cross-tenant reports when tenant_aware is enabled', function () {
        config()->set('data-lens.tenant_aware', true);

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $reportB = CustomReport::factory()->create([
            'tenant_id' => $tenantB->id,
            'data_model' => User::class,
            'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
        ]);

        Context::add('tenant_id', $tenantA->id);

        try {
            expect(fn () => app(ReportInspector::class)->describe($reportB))
                ->toThrow(InvalidReportDefinition::class);
        } finally {
            Context::forget('tenant_id');
        }
    });

    test('ApiAccessComponent preserves stored api_key server-side and ignores client-supplied hash', function () {
        $owner = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $owner->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', 'real-secret')),
        ]);

        $mutated = ApiAccessComponent::preserveExistingApiKey([
            'settings' => [
                'api' => [
                    'enabled' => true,
                    'auth_type' => ApiAuthType::API_KEY->value,
                    'api_key' => hash('sha256', 'attacker-chosen'),
                ],
            ],
        ], $report);

        expect($mutated['settings']['api']['api_key'])->toBe(hash('sha256', 'real-secret'));
    });

    test('the report page keeps the stored api_key hash out of Livewire state when the info section is hidden', function (): void {
        config()->set('data-lens.features.report_info_section_visible', false);

        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $owner->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY),
        ]);
        $report->generateApiKey();
        $report->users()->attach($viewer->id);
        $storedHash = $report->fresh()->getApiSettings()->apiKey;

        $this->actingAs($viewer);

        $component = Livewire::test(ViewCustomReport::class, ['record' => $report->id]);

        expect(data_get($component->get('data'), 'settings.api.api_key'))->toBeNull()
            ->and(json_encode($component->snapshot))->not->toContain($storedHash);
    });

    test('DataLensApiAuth returns 404 when API is globally disabled', function () {
        config()->set('data-lens.api.enabled', false);

        $report = CustomReport::factory()->createSimple([
            'api_uuid' => (string) Str::uuid(),
            'creator_id' => User::factory()->create()->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
        ]);

        $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data")
            ->assertStatus(404);
    });

    test('DataLensApiAuth refuses reports belonging to a disabled or nonexistent panel on global routes', function (): void {
        $owner = User::factory()->create();

        $missingPanelReport = CustomReport::factory()->createSimple([
            'api_uuid' => (string) Str::uuid(),
            'creator_id' => $owner->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::NONE),
        ]);
        $missingPanelReport->forceFill(['panel_id' => 'nonexistent-panel'])->saveQuietly();

        $this->getJson("/api/data-lens/reports/{$missingPanelReport->api_uuid}/data")
            ->assertStatus(404);
    });

    test('DataLensApiAuth rate-limits requests and logs failed auth without leaking keys', function (): void {
        Log::spy();
        config()->set('data-lens.api.rate_limit_per_minute', 2);

        $owner = User::factory()->create();
        $apiKey = Str::random(64);
        $report = CustomReport::factory()->createSimple([
            'api_uuid' => (string) Str::uuid(),
            'creator_id' => $owner->id,
            'data_model' => User::class,
            'settings' => createReportSettings(true, ApiAuthType::API_KEY, hash('sha256', $apiKey)),
        ]);

        $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data", ['X-API-Key' => 'wrong-1'])->assertStatus(401);
        $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data", ['X-API-Key' => 'wrong-2'])->assertStatus(401);
        $this->getJson("/api/data-lens/reports/{$report->api_uuid}/data", ['X-API-Key' => $apiKey])->assertStatus(429);

        Log::shouldHaveReceived('warning')->twice();
    });

    test('DefaultCustomReportPolicy denies manageSchedules and manageApi to view-only shared users', function (): void {
        config()->set('data-lens.scheduling.enabled', true);
        config()->set('data-lens.api.enabled', true);
        config()->set('data-lens.exports.enabled', true);

        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
        $report->users()->attach($viewer->id);
        $report = $report->fresh();

        $this->actingAs($viewer);
        expect(Utils::canManageSchedules($report))->toBeFalse()
            ->and(Utils::canManageApi($report))->toBeFalse()
            ->and(Utils::canExport($report))->toBeTrue();

        $this->actingAs($owner);
        expect(Utils::canManageSchedules($report))->toBeTrue()
            ->and(Utils::canManageApi($report))->toBeTrue()
            ->and(Utils::canExport($report))->toBeTrue();
    });

    test('Livewire SummaryWidget rejects client-side tampering of locked summaryId property', function (): void {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $owner->id,
            'data_model' => User::class,
        ]);
        $summary = CustomReportSummary::create([
            'custom_report_id' => $report->id,
            'name' => 'Private Summary',
            'type' => 'table',
            'cache_enabled' => false,
            'configuration' => [
                'grouping' => ['columns' => []],
                'aggregations' => [['id' => 'cnt', 'function' => 'count', 'source_column' => 'id']],
            ],
        ]);

        $this->actingAs($stranger);

        expect(fn () => Livewire::test(StatsOverviewWidget::class, ['summaryId' => null])
            ->set('summaryId', $summary->id))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });
});

class PolicyWithoutViewMethod
{
    public function update(Model $user, CustomReport $report): bool
    {
        return true;
    }
}
