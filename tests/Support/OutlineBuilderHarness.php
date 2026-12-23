<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Support;

use Illuminate\Support\ViewErrorBag;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Padmission\DataLens\Filters\Builder\FilterOutlineField;
use Padmission\DataLens\Filters\Table\TableFilterBuilder;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use RuntimeException;

/**
 * Drives the outline filter builder the way people use it: in the report's
 * edit slide-over on the View page.
 */
final class OutlineBuilderHarness
{
    /**
     * @param  array<int, array<string, mixed>>  $filters
     */
    public static function report(array $filters, ?string $globalLogic = 'or', string $model = Post::class, ?int $creatorId = null): CustomReport
    {
        return CustomReport::factory()->createSimple([
            'creator_id' => $creatorId ?? auth()->id(),
            'data_model' => $model,
            'name' => 'Outline builder report',
            'columns' => [
                ['field' => 'title', 'label' => 'Title', 'type' => 'text', 'relationship' => null, 'format' => []],
            ],
            'filters' => $filters,
            'settings' => [
                'filters' => $globalLogic === null ? [] : ['global_logic_operator' => $globalLogic],
                'api' => ['enabled' => false],
            ],
        ]);
    }

    public static function open(CustomReport $report): Testable
    {
        return Livewire::test(ViewCustomReport::class, ['record' => $report->getKey()])
            ->mountAction('edit');
    }

    public static function field(Testable $component): FilterOutlineField
    {
        $livewire = $component->instance();
        $schema = $livewire->getSchema($livewire->getMountedActionSchemaName());

        foreach ($schema->getFlatComponents(withHidden: true) as $candidate) {
            if ($candidate instanceof FilterOutlineField) {
                return $candidate;
            }
        }

        throw new RuntimeException('The outline filter builder is not on the form.');
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function call(Testable $component, string $method, array $arguments = []): Testable
    {
        return $component->call('callSchemaComponentMethod', self::field($component)->getKey(), $method, $arguments);
    }

    /**
     * The builder's groups in order. Form state keys them by id.
     */
    public static function state(Testable $component): array
    {
        return array_values($component->get('mountedActions.0.data.filters') ?? []);
    }

    /**
     * A form state path, given one that starts with the group's position,
     * e.g. "0.data.expressions.0.data.value".
     */
    public static function statePath(Testable $component, string $path = ''): string
    {
        $keys = array_keys($component->get('mountedActions.0.data.filters') ?? []);
        $path = (string) preg_replace_callback('/^(\d+)/', fn (array $match): string => (string) ($keys[(int) $match[1]] ?? $match[1]), $path);

        return 'mountedActions.0.data.filters' . ($path === '' ? '' : '.' . $path);
    }

    public static function html(Testable $component): string
    {
        view()->share('errors', new ViewErrorBag);

        return self::field($component)->toHtml();
    }

    public static function text(Testable $component): string
    {
        $html = preg_replace('/<style.*?<\/style>/s', '', self::html($component)) ?? '';

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    public static function save(Testable $component): Testable
    {
        return $component->callMountedAction();
    }

    /**
     * The ids a report's filters match, for comparing meaning when the SQL
     * is restructured (for example "(a and b)" vs "(a) and (b)").
     *
     * @return array<int, int>
     */
    public static function matchingIds(CustomReport $report): array
    {
        $report = CustomReport::query()->findOrFail($report->getKey());
        $model = $report->data_model;
        $query = $model::query();

        TableFilterBuilder::apply($query, $report->filters, $model, $report->settings?->filters?->globalLogicOperator, $report);

        return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The SQL a report's filters produce, so two versions can be compared
     * for meaning rather than for JSON spelling.
     */
    public static function sql(CustomReport $report): string
    {
        $report = CustomReport::query()->findOrFail($report->getKey());
        $model = $report->data_model;
        $query = $model::query();

        TableFilterBuilder::apply($query, $report->filters, $model, $report->settings?->filters?->globalLogicOperator, $report);

        return (string) preg_replace('/laravel_reserved_\d+/', 'laravel_reserved_N', $query->toRawSql());
    }
}
