<?php

declare(strict_types=1);

use Filament\Tables\Table;
use Livewire\Livewire;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Fixtures\CustomFields\RowsFieldType;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;
use Relaticle\CustomFields\Facades\CustomFieldsType;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Spatie\SimpleExcel\SimpleExcelReader;

require_once __DIR__ . '/../Support/custom-dashboards-plugin-stubs.php';

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    CustomFieldsType::register([RowsFieldType::class]);
});

function rowValuesContact(string $name, string $code, string $type, mixed $value): Contact
{
    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => Contact::class, 'code' => 'main'],
        ['name' => 'Main', 'type' => 'section', 'active' => true],
    );

    $field = CustomField::create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $section->getKey(),
        'code' => $code,
        'name' => ucfirst($code),
        'type' => $type,
        'active' => true,
    ]);

    $contact = Contact::create(['name' => $name]);
    $contact->customFieldValues()->create([
        'custom_field_id' => $field->getKey(),
        $field->getValueColumn() => $value,
    ]);

    return $contact;
}

function rowValuesReport(string $code, ColumnType $type = ColumnType::TEXT, array $format = []): CustomReport
{
    return (new CustomReportFactory)->createSimple([
        'data_model' => Contact::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ['field' => "custom_fields::{$code}", 'label' => 'Custom Field', 'type' => $type->value, 'format' => $format],
        ],
        'creator_id' => auth()->id(),
    ]);
}

function rowValuesExportedCell(CustomReport $report): string
{
    $path = sys_get_temp_dir() . '/' . uniqid('data_lens_row_values_', true) . '.csv';

    try {
        app(StreamingExportWriter::class)->write(new CustomReportExport($report), $path);

        $rows = iterator_to_array(SimpleExcelReader::create($path)->noHeaderRow()->getRows(), false);

        return $rows[1][1];
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
}

function rowValuesApiValue(CustomReport $report): mixed
{
    $row = app(ReportDataService::class)->getData($report)->items()[0];

    return array_values($row)[1];
}

it('renders report results when a custom field stores a list of rows', function (): void {
    rowValuesContact('Briefed Contact', 'briefings', 'rows', [
        ['date' => '2026-03-13', 'outcome' => 'Attended'],
        ['date' => '2026-03-26', 'outcome' => 'Missed'],
    ]);

    Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => rowValuesReport('briefings'),
        'pageClass' => ViewCustomReport::class,
    ])
        ->assertSuccessful()
        ->assertSee('Briefed Contact')
        ->assertSee("2026-03-13 \u{2014} Attended")
        ->assertSee("2026-03-26 \u{2014} Missed");
});

it('renders a dashboard report table when a custom field stores a list of rows', function (): void {
    $contact = rowValuesContact('Briefed Contact', 'briefings', 'rows', [
        ['date' => '2026-03-13', 'outcome' => 'Attended'],
        ['date' => '2026-03-26', 'outcome' => 'Missed'],
    ]);

    $widget = app(DataLensReportTableWidget::class);
    $widget->reportId = rowValuesReport('briefings')->id;

    $column = collect($widget->table(Table::make($widget))->getColumns())->last();

    expect($column->record($contact->fresh())->toEmbeddedHtml())
        ->toContain("2026-03-13 \u{2014} Attended")
        ->toContain("2026-03-26 \u{2014} Missed");
});

it('leaves the stored rows untouched in the export and the api payload', function (): void {
    $rows = [
        ['date' => '2026-03-13', 'outcome' => 'Attended'],
        ['date' => '2026-03-26', 'outcome' => 'Missed'],
    ];

    rowValuesContact('Briefed Contact', 'briefings', 'rows', $rows);

    $report = rowValuesReport('briefings');

    expect(rowValuesApiValue($report))->toBe($rows)
        ->and(rowValuesExportedCell($report))->toBe('2026-03-13, Attended, 2026-03-26, Missed');
});

it('keeps a flat multiple choice custom field as a list in results, exports and the api payload', function (): void {
    rowValuesContact('Tagged Contact', 'interests', 'tags-input', ['alpha', 'beta']);

    $report = rowValuesReport('interests');

    Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => $report,
        'pageClass' => ViewCustomReport::class,
    ])
        ->assertSuccessful()
        ->assertSee('alpha, beta');

    expect(rowValuesApiValue($report))->toBe(['alpha', 'beta'])
        ->and(rowValuesExportedCell($report))->toBe('alpha, beta');
});

it('keeps a format setting on a custom field column in report results', function (): void {
    rowValuesContact('Scored Contact', 'score', 'number', 7300);

    Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => rowValuesReport('score', ColumnType::NUMBER, ['divide_by' => 100]),
        'pageClass' => ViewCustomReport::class,
    ])
        ->assertSuccessful()
        ->assertSee('73')
        ->assertDontSee('7300');
});

it('adds no formatter to an ordinary column of a rendered table', function (): void {
    rowValuesContact('Tagged Contact', 'interests', 'tags-input', ['alpha', 'beta']);

    [$nameColumn] = TableColumnBuilder::forDisplay(rowValuesReport('interests'));

    expect($nameColumn->hasStateFormatting())->toBeFalse();
});
