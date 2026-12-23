<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Padmission\DataLens\Casts\ColumnDataCast;
use Padmission\DataLens\Casts\FilterDataCast;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;

class ReportInspector
{
    public function __construct(
        private readonly ReportDataService $reportData,
        private readonly ReportDefinitionText $text,
    ) {}

    public function definitionOf(CustomReport $report): ReportDefinition
    {
        return ReportDefinition::from([
            'data_model' => $report->getAttribute('data_model'),
            'columns' => ColumnDataCast::normalizeRows($this->decode($report->getRawOriginal('columns'))),
            'filter_groups' => FilterDataCast::normalizeGroups($this->decode($report->getRawOriginal('filters'))),
            'summaries' => $this->summariesOf($report),
        ]);
    }

    /**
     * @throws InvalidReportDefinition
     */
    public function describe(CustomReport $report): ReportDescription
    {
        if (Utils::isTenantEnabled()) {
            $currentTenantId = TenantResolver::getTenantId();

            if ($currentTenantId === null) {
                throw InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.tenant_required'));
            }

            $reportTenantKey = $report->getTenantKey();

            if ($reportTenantKey !== null && (string) $reportTenantKey !== $currentTenantId) {
                throw InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.tenant_required'));
            }
        }

        $columns = TableColumnBuilder::keptColumnData($report);
        $fullNames = $this->columnKeys($columns->all());

        $sampleSize = max(0, min(5, (int) config('data-lens.builder.sample_rows', 5)));

        return new ReportDescription(
            definitionText: $this->definitionText($report, $columns->all()),
            rowCount: $this->reportData->getCount($report),
            columnLabels: array_combine($fullNames, $columns->map(fn (ColumnData $column): string => $column->label)->all()),
            sampleRows: array_map(
                fn (array $values): array => array_combine(
                    array_slice($fullNames, 0, count($values)),
                    array_slice($values, 0, count($fullNames)),
                ),
                $this->reportData->getSampleValues($report, $sampleSize),
            ),
        );
    }

    /**
     * @param  array<int, ColumnData>  $columns
     * @return list<string>
     */
    private function columnKeys(array $columns): array
    {
        $ownNames = array_fill_keys(array_map(fn (ColumnData $column): string => $column->getFullName(), $columns), true);
        $used = [];
        $keys = [];

        foreach ($columns as $column) {
            $name = $column->getFullName();
            $key = $name;

            // A repeat never takes a key that is another column's own field name.
            for ($suffix = 2; isset($used[$key]) || ($key !== $name && isset($ownNames[$key])); $suffix++) {
                $key = "{$name}__{$suffix}";
            }

            $used[$key] = true;
            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * @return array<int, SummaryDefinition>
     */
    private function summariesOf(CustomReport $report): array
    {
        return $report->summaries()->orderBy('id')->get()
            ->map(fn (CustomReportSummary $summary): SummaryDefinition => new SummaryDefinition(
                $summary->getKey(),
                (string) $summary->getAttribute('name'),
                (array) $summary->getAttribute('configuration'),
            ))
            ->all();
    }

    /**
     * @param  array<int, ColumnData>  $columns
     */
    private function definitionText(CustomReport $report, array $columns): string
    {
        $applied = new ReportDefinition(
            $report->getAttribute('data_model'),
            $columns,
            $report->getAttribute('filters')->toCollection()->all(),
            $this->summariesOf($report),
        );

        return $this->text->forReport(
            $applied,
            $report->settings?->filters?->globalLogicOperator->value ?? 'or',
            $this->reportData->summaryFieldOptions($report),
        );
    }

    /**
     * @return array<int, mixed>
     */
    private function decode(?string $json): array
    {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
