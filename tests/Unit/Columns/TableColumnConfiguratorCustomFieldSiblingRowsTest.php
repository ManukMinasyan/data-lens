<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);
});

function configuratorSiblingField(string $sectionCode, string $code): CustomField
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
        'type' => 'text',
        'active' => true,
    ]);
}

it('reads each record\'s value from whichever sibling field row it actually has', function (): void {
    $fieldV1 = configuratorSiblingField('v1', 'hmis_id');
    $fieldV2 = configuratorSiblingField('v2', 'hmis_id');

    $onV1 = Contact::create(['name' => 'On V1']);
    $onV2 = Contact::create(['name' => 'On V2']);

    $onV1->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), $fieldV1->getValueColumn() => 'value-from-v1']);
    $onV2->customFieldValues()->create(['custom_field_id' => $fieldV2->getKey(), $fieldV2->getValueColumn() => 'value-from-v2']);

    $columnData = new ColumnData(
        field: 'custom_fields::hmis_id',
        label: 'HMIS Id',
        type: ColumnType::TEXT,
    );

    $column = TextColumn::make('hmis_id');
    app(TableColumnConfigurator::class)->configure(new Contact, $column, $columnData);

    $stateUsing = $column->getGetStateUsingCallback();

    expect($stateUsing($onV1->fresh()))->toBe('value-from-v1')
        ->and($stateUsing($onV2->fresh()))->toBe('value-from-v2');
});

it('still reads the value when only one field row exists for the code (regression)', function (): void {
    $field = configuratorSiblingField('main', 'single_version_field');

    $contact = Contact::create(['name' => 'Solo']);
    $contact->customFieldValues()->create(['custom_field_id' => $field->getKey(), $field->getValueColumn() => 'solo-value']);

    $columnData = new ColumnData(
        field: 'custom_fields::single_version_field',
        label: 'Field',
        type: ColumnType::TEXT,
    );

    $column = TextColumn::make('single_version_field');
    app(TableColumnConfigurator::class)->configure(new Contact, $column, $columnData);

    $stateUsing = $column->getGetStateUsingCallback();

    expect($stateUsing($contact->fresh()))->toBe('solo-value');
});
