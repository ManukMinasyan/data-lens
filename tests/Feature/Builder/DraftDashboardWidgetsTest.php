<?php

declare(strict_types=1);

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Widgets\CustomDashboards\Concerns\LoadsDataLensConfiguration;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensChartWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensStatsWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensSummaryTableWidget;

require_once __DIR__ . '/../../Support/custom-dashboards-plugin-stubs.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->saved = CustomReport::factory()->createQuietly(['name' => 'Saved report', 'creator_id' => $this->user->id, 'data_model' => User::class]);
    $this->draft = CustomReport::factory()->draft()->createQuietly(['name' => 'Draft report', 'creator_id' => $this->user->id, 'data_model' => User::class]);
    $this->savedSummary = CustomReportSummary::factory()->create(['custom_report_id' => $this->saved->id, 'name' => 'Saved summary']);
    $this->draftSummary = CustomReportSummary::factory()->create(['custom_report_id' => $this->draft->id, 'name' => 'Draft summary']);
});

function widgetPicker(): object
{
    return new class
    {
        use LoadsDataLensConfiguration;

        public static function reports(bool $requireSummaries): Select
        {
            return self::getReportSelectField($requireSummaries);
        }

        public static function summaries(): Select
        {
            return self::getSummarySelectField();
        }

        public static function widgets(WidgetType $type): Select
        {
            return self::getWidgetSelectField($type);
        }
    };
}

function pickerOptions(Select $select, array $state = []): array
{
    $property = new ReflectionProperty($select, 'options');
    $options = $property->getValue($select);

    $get = Mockery::mock(Get::class);
    $get->shouldReceive('__invoke')->andReturnUsing(fn (string $path = '') => $state[$path] ?? null);

    return $options($get);
}

function placementFor(DataLensDashboardWidgetConfiguration $configuration): Model
{
    return (new class extends Model {})->setRelation('configuration', $configuration);
}

it('lists saved reports, not drafts, in the report picker', function (bool $requireSummaries) {
    $options = pickerOptions(widgetPicker()::reports($requireSummaries));

    expect($options)->toHaveKey($this->saved->id)->not->toHaveKey($this->draft->id);
})->with([true, false]);

it('lists no summaries of a draft in the summary picker', function () {
    expect(pickerOptions(widgetPicker()::summaries(), ['custom_report_id' => $this->saved->id]))->toHaveKey($this->savedSummary->id)
        ->and(pickerOptions(widgetPicker()::summaries(), ['custom_report_id' => $this->draft->id]))->toBe([]);
});

it('lists no widgets of a draft summary in the widget picker', function () {
    $this->draftSummary->update(['widget_configurations' => [[
        'id' => 'w1', 'title' => 'Chart', 'type' => 'chart', 'placement' => 'report_header',
        'configuration' => [], 'styling' => [], 'sort_order' => 0, 'is_active' => true,
    ]]]);
    $this->savedSummary->update(['widget_configurations' => $this->draftSummary->widget_configurations]);

    $state = fn (CustomReportSummary $summary): array => ['summary_id' => $summary->id, 'custom_report_id' => $summary->custom_report_id];

    expect(pickerOptions(widgetPicker()::widgets(WidgetType::CHART), $state($this->savedSummary)))->toHaveKey('w1')
        ->and(pickerOptions(widgetPicker()::widgets(WidgetType::CHART), $state($this->draftSummary)))->toBe([]);
});

it('renders no rows for a draft report stored in a report table widget', function () {
    $table = function (CustomReport $report): Table {
        $widget = app(DataLensReportTableWidget::class);
        $widget->reportId = $report->id;

        return $widget->table(Table::make($widget));
    };

    expect($table($this->saved)->hasQuery())->toBeTrue()
        ->and($table($this->draft)->hasQuery())->toBeFalse();
});

it('renders nothing for a draft summary stored in a summary table widget', function () {
    $columns = function (CustomReportSummary $summary): array {
        $widget = app(DataLensSummaryTableWidget::class);
        $widget->summaryId = $summary->id;

        return $widget->getTableColumns();
    };

    $widget = app(DataLensSummaryTableWidget::class);
    $widget->summaryId = $this->draftSummary->id;

    expect($columns($this->savedSummary))->not->toBe([])
        ->and($columns($this->draftSummary))->toBe([])
        ->and($widget->getTableData())->toBeEmpty();
});

it('leaves a chart or stats widget empty when its summary belongs to a draft', function (string $widgetClass, WidgetType $type) {
    $mounted = function (CustomReportSummary $summary) use ($widgetClass, $type): ?int {
        $summary->update(['configuration' => [
            'grouping' => ['columns' => [['field_name' => 'created_at', 'group_by' => 'month']]],
            'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
        ], 'widget_configurations' => [[
            'id' => 'w1', 'title' => 'Widget', 'type' => $type->value, 'placement' => 'report_header',
            'configuration' => [], 'styling' => [], 'sort_order' => 0, 'is_active' => true,
        ]]]);

        $widget = app($widgetClass);
        $widget->dashboardWidget = placementFor(new DataLensDashboardWidgetConfiguration([
            'custom_report_id' => $summary->custom_report_id,
            'summary_id' => $summary->id,
            'widget_id' => 'w1',
        ]));
        Closure::bind(fn () => $this->loadDataLensConfiguration($type), $widget, $widget::class)();

        return $widget->summaryId;
    };

    expect($mounted($this->savedSummary))->toBe($this->savedSummary->id)
        ->and($mounted($this->draftSummary))->toBeNull();
})->with([
    'chart' => [DataLensChartWidget::class, WidgetType::CHART],
    'stats' => [DataLensStatsWidget::class, WidgetType::STATS_OVERVIEW],
]);
