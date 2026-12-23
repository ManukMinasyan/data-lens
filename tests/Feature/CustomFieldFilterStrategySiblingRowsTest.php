<?php

declare(strict_types=1);

use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Enums\Conditions\SelectCondition;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Filters\Table\Strategies\CustomFieldFilterStrategy;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldOption;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);
});

function siblingFieldOnSection(string $entityType, string $sectionCode, string $code, string $type = 'text'): CustomField
{
    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => $entityType, 'code' => $sectionCode],
        ['name' => ucfirst($sectionCode), 'type' => 'section', 'active' => true],
    );

    return CustomField::create([
        'entity_type' => $entityType,
        'custom_field_section_id' => $section->getKey(),
        'code' => $code,
        'name' => ucfirst($code),
        'type' => $type,
        'active' => true,
    ]);
}

it('matches records across every sibling field row sharing a code', function (): void {
    $fieldV1 = siblingFieldOnSection(Contact::class, 'v1', 'hmis_id');
    $fieldV2 = siblingFieldOnSection(Contact::class, 'v2', 'hmis_id');

    $onV1 = Contact::create(['name' => 'On V1']);
    $onV2 = Contact::create(['name' => 'On V2']);
    $unrelated = Contact::create(['name' => 'Unrelated']);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV1->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $onV1->getKey(),
        $fieldV1->getValueColumn() => 'ABC123',
    ]);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV2->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $onV2->getKey(),
        $fieldV2->getValueColumn() => 'ABC123',
    ]);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV1->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $unrelated->getKey(),
        $fieldV1->getValueColumn() => 'ZZZ999',
    ]);

    $filter = new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            field: 'custom_fields::hmis_id',
            operator: TextCondition::EQUALS->value,
            value: 'ABC123',
        ),
    );

    $results = (new CustomFieldFilterStrategy)
        ->apply(Contact::query(), $filter, Contact::class)
        ->get();

    expect($results->pluck('id')->sort()->values()->all())
        ->toBe([$onV1->getKey(), $onV2->getKey()])
        ->and($results->pluck('id'))->not->toContain($unrelated->getKey());
});

it('still filters correctly when only one field row exists for the code (regression)', function (): void {
    $field = siblingFieldOnSection(Contact::class, 'main', 'employee_id');

    $matching = Contact::create(['name' => 'Matching']);
    $other = Contact::create(['name' => 'Other']);

    CustomFieldValue::create([
        'custom_field_id' => $field->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $matching->getKey(),
        $field->getValueColumn() => 'E-001',
    ]);

    CustomFieldValue::create([
        'custom_field_id' => $field->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $other->getKey(),
        $field->getValueColumn() => 'E-002',
    ]);

    $filter = new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            field: 'custom_fields::employee_id',
            operator: TextCondition::EQUALS->value,
            value: 'E-001',
        ),
    );

    $results = (new CustomFieldFilterStrategy)
        ->apply(Contact::query(), $filter, Contact::class)
        ->get();

    expect($results->pluck('id')->all())->toBe([$matching->getKey()]);
});

it('matches records across sibling rows when filtering a single-choice option by whichever sibling id the dropdown offered', function (): void {
    $fieldV1 = siblingFieldOnSection(Contact::class, 'v1', 'program', 'select');
    $fieldV2 = siblingFieldOnSection(Contact::class, 'v2', 'program', 'select');

    // Same real-world choice ("Rapid Rehousing"), two different option rows —
    // one per sibling field, exactly as cloning a form version would produce.
    $optionV1 = CustomFieldOption::create(['custom_field_id' => $fieldV1->getKey(), 'name' => 'Rapid Rehousing']);
    $optionV2 = CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Rapid Rehousing']);

    $onV1 = Contact::create(['name' => 'On V1']);
    $onV2 = Contact::create(['name' => 'On V2']);
    $unrelated = Contact::create(['name' => 'Unrelated']);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV1->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $onV1->getKey(),
        $fieldV1->getValueColumn() => $optionV1->getKey(),
    ]);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV2->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $onV2->getKey(),
        $fieldV2->getValueColumn() => $optionV2->getKey(),
    ]);

    // The filter UI only ever offers one sibling's option id (whichever
    // resolveDirectOptions() kept as canonical) — simulate that by filtering
    // on optionV1's id alone, never mentioning optionV2's id.
    $filter = new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            field: 'custom_fields::program',
            operator: SelectCondition::IN->value,
            value: [$optionV1->getKey()],
        ),
    );

    $results = (new CustomFieldFilterStrategy)
        ->apply(Contact::query(), $filter, Contact::class)
        ->get();

    expect($results->pluck('id')->sort()->values()->all())
        ->toBe([$onV1->getKey(), $onV2->getKey()])
        ->and($results->pluck('id'))->not->toContain($unrelated->getKey());
});

it('still filters a single-choice option correctly when only one field row exists for the code (regression)', function (): void {
    $field = siblingFieldOnSection(Contact::class, 'main', 'single_version_program', 'select');

    $option = CustomFieldOption::create(['custom_field_id' => $field->getKey(), 'name' => 'Only Option']);
    $otherOption = CustomFieldOption::create(['custom_field_id' => $field->getKey(), 'name' => 'Other Option']);

    $matching = Contact::create(['name' => 'Matching']);
    $other = Contact::create(['name' => 'Other']);

    CustomFieldValue::create([
        'custom_field_id' => $field->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $matching->getKey(),
        $field->getValueColumn() => $option->getKey(),
    ]);

    CustomFieldValue::create([
        'custom_field_id' => $field->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $other->getKey(),
        $field->getValueColumn() => $otherOption->getKey(),
    ]);

    $filter = new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            field: 'custom_fields::single_version_program',
            operator: SelectCondition::IN->value,
            value: [$option->getKey()],
        ),
    );

    $results = (new CustomFieldFilterStrategy)
        ->apply(Contact::query(), $filter, Contact::class)
        ->get();

    expect($results->pluck('id')->all())->toBe([$matching->getKey()]);
});
