<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\CustomFieldExpressionCompiler;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    // The package's global scopes require a field to sit inside an active
    // section, so the section is part of a valid fixture, not incidental.
    $section = CustomFieldSection::create([
        'entity_type' => Contact::class,
        'code' => 'main',
        'name' => 'Main',
        'type' => 'section',
        'active' => true,
    ]);

    $this->customField = CustomField::create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $section->getKey(),
        'code' => 'emergency_phone',
        'name' => 'Emergency Phone',
        'type' => 'text',
        'active' => true,
    ]);
});

function setCustomFieldValue(CustomField $field, Contact $contact, ?string $value): void
{
    CustomFieldValue::create([
        'custom_field_id' => $field->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $contact->getKey(),
        $field->getValueColumn() => $value,
    ]);
}

function contactFallbackReport(array $sources, bool $treatBlankAsMissing = true): CustomReport
{
    return CustomReport::factory()->create([
        'data_model' => Contact::class,
        'columns' => [[
            'field' => 'fb_contact',
            'label' => 'Best Contact',
            'type' => ColumnType::TEXT->value,
            'classification' => ColumnClassification::FALLBACK->value,
            'fallback' => ['sources' => $sources, 'treat_blank_as_missing' => $treatBlankAsMissing],
        ]],
    ]);
}

it('compiles a real custom field to a correlated subquery with a bound id', function (): void {
    $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::emergency_phone');

    expect($compiled)->not->toBeNull()
        ->and($compiled->sql)->toContain('text_value')
        ->and($compiled->sql)->toContain('custom_field_values')
        ->and($compiled->bindings)->toContain($this->customField->getKey())
        ->and($compiled->sql)->not->toContain('custom_fields::');
});

it('resolves a custom field value through a fallback column', function (): void {
    $contact = Contact::create(['name' => 'Has CF', 'phone' => null]);
    setCustomFieldValue($this->customField, $contact, '555-CUSTOM');

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'custom_fields::emergency_phone'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect($row->fallback_fb_contact)->toBe('555-CUSTOM');
});

it('prefers an earlier native column over a later custom field', function (): void {
    $contact = Contact::create(['name' => 'Both', 'phone' => '555-NATIVE']);
    setCustomFieldValue($this->customField, $contact, '555-CUSTOM');

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'custom_fields::emergency_phone'],
    ]);

    expect(app(ReportDataService::class)->buildQuery($report)->first()->fallback_fb_contact)
        ->toBe('555-NATIVE');
});

it('treats a blank custom field value as missing', function (): void {
    $contact = Contact::create(['name' => 'Blank CF', 'phone' => null]);
    setCustomFieldValue($this->customField, $contact, '   ');

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'custom_fields::emergency_phone'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(app(ReportDataService::class)->buildQuery($report)->first()->fallback_fb_contact)
        ->toBe('None');
});

it('falls through when the contact has no custom field value row at all', function (): void {
    Contact::create(['name' => 'No CF', 'phone' => null]);

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'custom_fields::emergency_phone'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(app(ReportDataService::class)->buildQuery($report)->first()->fallback_fb_contact)
        ->toBe('None');
});

it('scopes the custom field value to the owning record', function (): void {
    $a = Contact::create(['name' => 'A', 'phone' => null]);
    $b = Contact::create(['name' => 'B', 'phone' => null]);
    setCustomFieldValue($this->customField, $a, 'A-VALUE');
    setCustomFieldValue($this->customField, $b, 'B-VALUE');

    $report = contactFallbackReport([['type' => 'column', 'field' => 'custom_fields::emergency_phone']]);

    $rows = app(ReportDataService::class)->buildQuery($report)->orderBy('id')->get();

    expect($rows->pluck('fallback_fb_contact')->all())->toBe(['A-VALUE', 'B-VALUE']);
});

it('binds the custom field id rather than inlining it', function (): void {
    $report = contactFallbackReport([['type' => 'column', 'field' => 'custom_fields::emergency_phone']]);

    $query = app(ReportDataService::class)->buildQuery($report);

    expect($query->getBindings())->toContain($this->customField->getKey());
});

it('drops the custom field source when the integration is disabled', function (): void {
    config()->set('data-lens.integrations.custom_fields', false);

    $contact = Contact::create(['name' => 'Disabled', 'phone' => null]);
    setCustomFieldValue($this->customField, $contact, '555-CUSTOM');

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'custom_fields::emergency_phone'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(app(ReportDataService::class)->buildQuery($report)->first()->fallback_fb_contact)
        ->toBe('None');
});

it('produces executable sql', function (): void {
    Contact::create(['name' => 'Exec', 'phone' => null]);

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'custom_fields::emergency_phone'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(fn () => app(ReportDataService::class)->buildQuery($report)->get())
        ->not->toThrow(QueryException::class);

    expect(DB::table('custom_field_values')->count())->toBe(0);
});

it('sorts by a custom field through the shared compiler', function (): void {
    $b = Contact::create(['name' => 'B']);
    $a = Contact::create(['name' => 'A']);
    setCustomFieldValue($this->customField, $b, 'zzz');
    setCustomFieldValue($this->customField, $a, 'aaa');

    $model = new Contact;
    $compiled = CustomFieldExpressionCompiler::compile($model, 'custom_fields::emergency_phone');

    $names = Contact::query()
        ->orderByRaw("{$compiled->sql} asc", $compiled->bindings)
        ->pluck('name')
        ->all();

    expect($names)->toBe(['A', 'B']);
});

it('computes a calculated field from a real custom field operand', function (): void {
    $numeric = CustomField::create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $this->customField->custom_field_section_id,
        'code' => 'bonus', 'name' => 'Bonus', 'type' => 'number', 'active' => true,
    ]);

    $contact = Contact::create(['name' => 'Calc']);
    CustomFieldValue::create([
        'custom_field_id' => $numeric->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $contact->getKey(),
        $numeric->getValueColumn() => 21,
    ]);

    $report = CustomReport::factory()->create([
        'data_model' => Contact::class,
        'columns' => [
            [
                'field' => 'custom_fields::bonus', 'label' => 'Bonus',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
            [
                'field' => 'calc_double_bonus', 'label' => 'Double Bonus',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => 'custom_fields::bonus',
                    'operation' => '*', 'rightOperand' => '2',
                    'leftOperandType' => 'column', 'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    $row = app(ReportDataService::class)->buildQuery($report)->first();

    expect((float) $row->calculated_calc_double_bonus)->toBe(42.0);
});

it('binds the custom field id in a calculated expression rather than inlining it', function (): void {
    $report = CustomReport::factory()->create([
        'data_model' => Contact::class,
        'columns' => [
            [
                'field' => 'custom_fields::emergency_phone', 'label' => 'EP',
                'type' => ColumnType::TEXT->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
            [
                'field' => 'calc_x', 'label' => 'X',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => 'custom_fields::emergency_phone',
                    'operation' => '+', 'rightOperand' => '1',
                    'leftOperandType' => 'column', 'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    $query = app(ReportDataService::class)->buildQuery($report);

    expect($query->toSql())->not->toContain('custom_fields::')
        ->and($query->getBindings())->toContain($this->customField->getKey());
});

it('keeps bindings distinct when two custom field operands emit identical sql', function (): void {
    $section = $this->customField->custom_field_section_id;
    $rent = CustomField::create([
        'entity_type' => Contact::class, 'custom_field_section_id' => $section,
        'code' => 'rent', 'name' => 'Rent', 'type' => 'number', 'active' => true,
    ]);
    $util = CustomField::create([
        'entity_type' => Contact::class, 'custom_field_section_id' => $section,
        'code' => 'util', 'name' => 'Util', 'type' => 'number', 'active' => true,
    ]);

    $contact = Contact::create(['name' => 'Sums']);
    CustomFieldValue::create(['custom_field_id' => $rent->getKey(), 'entity_type' => Contact::class, 'entity_id' => $contact->getKey(), $rent->getValueColumn() => 100]);
    CustomFieldValue::create(['custom_field_id' => $util->getKey(), 'entity_type' => Contact::class, 'entity_id' => $contact->getKey(), $util->getValueColumn() => 25]);

    $report = CustomReport::factory()->create(['data_model' => Contact::class, 'columns' => [
        ['field' => 'custom_fields::rent', 'label' => 'Rent', 'type' => ColumnType::NUMBER->value, 'classification' => ColumnClassification::SIMPLE->value],
        ['field' => 'custom_fields::util', 'label' => 'Util', 'type' => ColumnType::NUMBER->value, 'classification' => ColumnClassification::SIMPLE->value],
        ['field' => 'calc_gross', 'label' => 'Gross', 'type' => ColumnType::NUMBER->value, 'classification' => ColumnClassification::CALCULATED->value,
            'calculated_expression' => [
                'leftOperand' => 'custom_fields::rent', 'operation' => '+', 'rightOperand' => 'custom_fields::util',
                'leftOperandType' => 'column', 'rightOperandType' => 'column',
            ]],
    ]]);

    $query = app(ReportDataService::class)->buildQuery($report);

    // Both operands compile to the same parameterised SQL and differ only in
    // their bound id; keying by SQL text collapsed them and summed util twice.
    expect($query->getBindings())->toBe([$rent->getKey(), $util->getKey()])
        ->and((float) $query->first()->calculated_calc_gross)->toBe(125.0);
});

// The compiler always handled relationship paths; until the source row gained a
// relationship picker there was no way to ask for one.
it('resolves a custom field through a relationship source', function (): void {
    $parent = Contact::create(['name' => 'Parent']);
    $child = Contact::create(['name' => 'Child', 'phone' => null, 'parent_id' => $parent->getKey()]);
    setCustomFieldValue($this->customField, $parent, '555-PARENT');

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'custom_fields::emergency_phone', 'relationship' => 'parent'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    $rows = app(ReportDataService::class)->buildQuery($report)->orderBy('id')->get()->keyBy('id');

    expect($rows[$child->getKey()]->fallback_fb_contact)->toBe('555-PARENT')
        ->and($rows[$parent->getKey()]->fallback_fb_contact)->toBe('None');
});

it('reports a source it cannot resolve instead of leaving it to vanish', function (): void {
    $definition = FallbackDefinition::from(['sources' => [
        ['type' => 'column', 'field' => 'name'],
        ['type' => 'column', 'field' => 'custom_fields::does_not_exist'],
        ['type' => 'literal', 'literal' => 'None'],
    ]]);

    $unresolvable = FallbackExpressionCompiler::unresolvableSources($definition, new Contact);

    expect($unresolvable)->toHaveCount(1)
        ->and($unresolvable[0]->field)->toBe('custom_fields::does_not_exist');
});

it('refuses a to-many relationship source and reports it', function (): void {
    $definition = FallbackDefinition::from(['sources' => [
        ['type' => 'column', 'field' => 'name', 'relationship' => 'contacts'],
    ]]);

    expect(FallbackExpressionCompiler::unresolvableSources($definition, new User))->toHaveCount(1);
});

// This used to assert the opposite: a relationship column source was refused
// because qualifying it with the relation name emitted a table that is not in
// the query. It now correlates instead.
it('correlates a relationship column source instead of naming an absent table', function (): void {
    $user = User::factory()->create(['name' => 'Owner']);
    Contact::create(['name' => 'Rel', 'phone' => null, 'user_id' => $user->getKey()]);

    $report = contactFallbackReport([
        ['type' => 'column', 'field' => 'name', 'relationship' => 'user'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    $query = app(ReportDataService::class)->buildQuery($report);

    expect($query->toSql())->toContain('select')
        ->and($query->first()->fallback_fb_contact)->toBe('Owner');
});
