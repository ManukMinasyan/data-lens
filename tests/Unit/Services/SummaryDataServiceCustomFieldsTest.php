<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Fixtures\CustomFields\RowsFieldType;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Relaticle\CustomFields\Facades\CustomFieldsType;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

function summarySiblingField(string $sectionCode, string $code, string $type = 'text'): CustomField
{
    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => Contact::class, 'code' => $sectionCode],
        ['name' => ucfirst($sectionCode), 'type' => 'section', 'active' => true],
    );

    return CustomField::create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $section->getKey(),
        'code' => $code,
        'name' => ucfirst($code),
        'type' => $type,
        'active' => true,
    ]);
}

function summaryGroupedByCustomField(CustomField $field, ?string $groupBy = null): array
{
    $report = (new CustomReportFactory)->createSimple([
        'data_model' => Contact::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ['field' => "custom_fields::{$field->code}", 'label' => $field->name, 'type' => ColumnType::TEXT->value],
        ],
        'creator_id' => auth()->id(),
    ]);

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => "custom_fields::{$field->code}", 'group_by' => $groupBy]]],
            'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
        ],
    ]);

    return app(SummaryDataService::class)
        ->getSummaryData($summary)
        ->pluck('total', "custom_fields__{$field->code}")
        ->all();
}

function extractSummaryFieldValue(SummaryDataService $service, $record, string $fieldName): mixed
{
    $method = new ReflectionMethod($service, 'extractFieldValue');
    $method->setAccessible(true);

    return $method->invoke($service, $record, $fieldName);
}

describe('SummaryDataService Custom Fields', function () {
    describe('isCustomField detection for grouping', function () {
        test('identifies direct custom fields', function () {
            expect(ModelService::isCustomField('custom_fields::department'))->toBeTrue();
            expect(ModelService::isCustomField('custom_fields::test_field'))->toBeTrue();
        });

        test('identifies relationship custom fields', function () {
            expect(ModelService::isCustomField('orders.custom_fields::category'))->toBeTrue();
            expect(ModelService::isCustomField('customer.custom_fields::industry'))->toBeTrue();
        });

        test('rejects non-custom fields', function () {
            expect(ModelService::isCustomField('name'))->toBeFalse();
            expect(ModelService::isCustomField('orders.total'))->toBeFalse();
            expect(ModelService::isCustomField('customer.email'))->toBeFalse();
        });
    });

    describe('identifyRequiredRelationships', function () {
        test('includes customFieldValues when grouping by custom field', function () {
            $service = app(SummaryDataService::class);

            $config = [
                'grouping' => [
                    'columns' => [
                        ['field_name' => 'custom_fields::department'],
                    ],
                ],
                'aggregations' => [],
            ];

            $method = new ReflectionMethod($service, 'identifyRequiredRelationships');
            $method->setAccessible(true);

            $relationships = $method->invoke($service, $config);

            expect($relationships)->toContain('customFieldValues');
        });

        test('includes relationship and customFieldValues for related custom fields', function () {
            $service = app(SummaryDataService::class);

            $config = [
                'grouping' => [
                    'columns' => [
                        ['field_name' => 'customer.custom_fields::industry'],
                    ],
                ],
                'aggregations' => [],
            ];

            $method = new ReflectionMethod($service, 'identifyRequiredRelationships');
            $method->setAccessible(true);

            $relationships = $method->invoke($service, $config);

            expect($relationships)->toContain('customer');
            expect($relationships)->toContain('customFieldValues');
        });

        test('does not include customFieldValues for regular fields', function () {
            $service = app(SummaryDataService::class);

            $config = [
                'grouping' => [
                    'columns' => [
                        ['field_name' => 'status'],
                        ['field_name' => 'customer.name'],
                    ],
                ],
                'aggregations' => [],
            ];

            $method = new ReflectionMethod($service, 'identifyRequiredRelationships');
            $method->setAccessible(true);

            $relationships = $method->invoke($service, $config);

            expect($relationships)->not->toContain('customFieldValues');
            expect($relationships)->toContain('customer');
        });
    });

    describe('extractFieldValue with sibling rows', function () {
        beforeEach(function (): void {
            config()->set('data-lens.integrations.custom_fields', true);
        });

        test('reads a record\'s value regardless of which sibling field row it lives on', function () {
            $fieldV1 = summarySiblingField('v1', 'hmis_id');
            $fieldV2 = summarySiblingField('v2', 'hmis_id');

            $onV1 = Contact::create(['name' => 'On V1']);
            $onV2 = Contact::create(['name' => 'On V2']);

            $onV1->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), $fieldV1->getValueColumn() => 'value-from-v1']);
            $onV2->customFieldValues()->create(['custom_field_id' => $fieldV2->getKey(), $fieldV2->getValueColumn() => 'value-from-v2']);

            $service = app(SummaryDataService::class);

            expect(extractSummaryFieldValue($service, $onV1->fresh(), 'custom_fields::hmis_id'))->toBe('value-from-v1')
                ->and(extractSummaryFieldValue($service, $onV2->fresh(), 'custom_fields::hmis_id'))->toBe('value-from-v2');
        });

        test('still reads the value when only one field row exists for the code (regression)', function () {
            $field = summarySiblingField('main', 'single_version_field');

            $contact = Contact::create(['name' => 'Solo']);
            $contact->customFieldValues()->create(['custom_field_id' => $field->getKey(), $field->getValueColumn() => 'solo-value']);

            $service = app(SummaryDataService::class);

            expect(extractSummaryFieldValue($service, $contact->fresh(), 'custom_fields::single_version_field'))->toBe('solo-value');
        });
    });

    describe('list custom fields', function () {
        beforeEach(function (): void {
            config()->set('data-lens.integrations.custom_fields', true);

            CustomFieldsType::register([RowsFieldType::class]);
        });

        test('groups records by a multiple choice custom field with one group per distinct list', function () {
            $field = summarySiblingField('main', 'interests', 'tags-input');

            foreach ([['alpha', 'beta'], ['alpha', 'beta'], ['alpha']] as $index => $interests) {
                Contact::create(['name' => "Tagged {$index}"])
                    ->customFieldValues()
                    ->create(['custom_field_id' => $field->getKey(), $field->getValueColumn() => $interests]);
            }

            Contact::create(['name' => 'Untagged']);

            expect(summaryGroupedByCustomField($field))->toEqual([
                'alpha, beta' => 2,
                'alpha' => 1,
                'NULL' => 1,
            ]);
        });

        test('labels a group of a custom field storing rows the way the report table shows it', function () {
            $field = summarySiblingField('main', 'briefings', 'rows');

            Contact::create(['name' => 'Briefed'])
                ->customFieldValues()
                ->create(['custom_field_id' => $field->getKey(), $field->getValueColumn() => [
                    ['date' => '2026-03-13', 'outcome' => 'Attended'],
                    ['date' => '2026-03-26', 'outcome' => 'Missed'],
                ]]);

            expect(summaryGroupedByCustomField($field))->toEqual([
                "2026-03-13 \u{2014} Attended, 2026-03-26 \u{2014} Missed" => 1,
            ]);
        });

        test('does not report a date grouping set on a list custom field', function () {
            Exceptions::fake();

            $field = summarySiblingField('main', 'interests', 'tags-input');

            Contact::create(['name' => 'Tagged'])
                ->customFieldValues()
                ->create(['custom_field_id' => $field->getKey(), $field->getValueColumn() => ['alpha', 'beta']]);

            expect(summaryGroupedByCustomField($field, groupBy: 'month'))->toEqual(['alpha, beta' => 1]);

            Exceptions::assertNothingReported();
        });

        test('leaves the minimum and maximum of a list custom field empty', function () {
            $field = summarySiblingField('main', 'interests', 'tags-input');

            Contact::create(['name' => 'Tagged'])
                ->customFieldValues()
                ->create(['custom_field_id' => $field->getKey(), $field->getValueColumn() => ['alpha', 'beta']]);

            $report = (new CustomReportFactory)->createSimple([
                'data_model' => Contact::class,
                'columns' => [
                    ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
                    ['field' => 'custom_fields::interests', 'label' => 'Interests', 'type' => ColumnType::TEXT->value],
                ],
                'creator_id' => auth()->id(),
            ]);

            $summary = CustomReportSummary::factory()->create([
                'custom_report_id' => $report->id,
                'configuration' => [
                    'grouping' => ['columns' => [['field_name' => 'name', 'group_by' => null]]],
                    'aggregations' => [
                        ['id' => 'lowest', 'source_column' => 'custom_fields::interests', 'function' => 'min', 'label' => 'Lowest'],
                        ['id' => 'highest', 'source_column' => 'custom_fields::interests', 'function' => 'max', 'label' => 'Highest'],
                    ],
                ],
            ]);

            expect(app(SummaryDataService::class)->getSummaryData($summary)->first())->toBe([
                'name' => 'Tagged',
                'lowest' => null,
                'highest' => null,
            ]);
        });
    });
});
