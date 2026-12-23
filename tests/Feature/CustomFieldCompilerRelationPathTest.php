<?php

declare(strict_types=1);

use Padmission\DataLens\Support\CustomFieldExpressionCompiler;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Relaticle\CustomFields\Enums\CustomFieldsFeature;
use Relaticle\CustomFields\FeatureSystem\FeatureConfigurator;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;
use Relaticle\CustomFields\Services\TenantContextService;

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);
});

function customFieldOn(string $entityType, string $code, string $type = 'text'): CustomField
{
    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => $entityType, 'code' => 'main'],
        ['name' => 'Main', 'type' => 'section', 'active' => true],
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

function customFieldOnSection(string $entityType, string $sectionCode, string $code, string $type = 'text'): CustomField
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

it('resolves a custom field on the declared morph branch', function (): void {
    $field = customFieldOn(PayableTargetA::class, 'branch_note');

    $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);

    $compiled = CustomFieldExpressionCompiler::compile(new Payable, 'custom_fields::branch_note', $encoded);

    expect($compiled)->not->toBeNull()
        ->and($compiled->bindings)->toContain($field->getKey())
        // The branch class must appear as a morph-type predicate, and the join
        // must target that branch's table.
        ->and($compiled->bindings)->toContain(PayableTargetA::class)
        ->and($compiled->sql)->toContain('payable_target_a');
});

it('returns null for a morph path with no declared branch', function (): void {
    customFieldOn(PayableTargetA::class, 'branch_note');

    // Bare `payeeable` carries no branch, so the target model is unknowable.
    expect(CustomFieldExpressionCompiler::compile(new Payable, 'custom_fields::branch_note', 'payeeable'))
        ->toBeNull();
});

it('aliases a self referential relation so the correlation is unambiguous', function (): void {
    customFieldOn(Contact::class, 'note');

    $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::note', 'parent');

    expect($compiled)->not->toBeNull()
        ->and($compiled->sql)->toContain('as `dl_rel_0`')
        // The outer table must not be re-used bare for the joined copy.
        ->and(substr_count($compiled->sql, '`contacts`.`id`'))->toBeLessThan(2);
});

it('executes a self referential path against the database', function (): void {
    $field = customFieldOn(Contact::class, 'note');

    $parent = Contact::create(['name' => 'Parent']);
    $child = Contact::create(['name' => 'Child', 'parent_id' => $parent->getKey()]);

    CustomFieldValue::create([
        'custom_field_id' => $field->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $parent->getKey(),
        $field->getValueColumn() => 'from-parent',
    ]);

    $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::note', 'parent');

    $value = Contact::query()
        ->whereKey($child->getKey())
        ->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)
        ->value('resolved');

    expect($value)->toBe('from-parent');
});

it('aliases every hop of a repeated relation segment', function (): void {
    customFieldOn(Contact::class, 'note');

    $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::note', 'parent.parent');

    expect($compiled)->not->toBeNull()
        ->and($compiled->sql)->toContain('as `dl_rel_0`')
        ->and($compiled->sql)->toContain('as `dl_rel_1`');
});

it('reads a record\'s value regardless of which sibling field row it lives on', function (): void {
    $fieldV1 = customFieldOnSection(Contact::class, 'v1', 'hmis_id');
    $fieldV2 = customFieldOnSection(Contact::class, 'v2', 'hmis_id');

    $onV1 = Contact::create(['name' => 'On V1']);
    $onV2 = Contact::create(['name' => 'On V2']);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV1->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $onV1->getKey(),
        $fieldV1->getValueColumn() => 'value-from-v1',
    ]);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV2->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $onV2->getKey(),
        $fieldV2->getValueColumn() => 'value-from-v2',
    ]);

    $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::hmis_id');

    expect($compiled)->not->toBeNull()
        ->and($compiled->bindings)->toContain($fieldV1->getKey())
        ->and($compiled->bindings)->toContain($fieldV2->getKey());

    $values = Contact::query()
        ->whereIn('id', [$onV1->getKey(), $onV2->getKey()])
        ->selectRaw("id, {$compiled->sql} as resolved", $compiled->bindings)
        ->pluck('resolved', 'id');

    expect($values[$onV1->getKey()])->toBe('value-from-v1')
        ->and($values[$onV2->getKey()])->toBe('value-from-v2');
});

it('sorts across sibling field rows rather than only the row getCustomField resolves', function (): void {
    $fieldV1 = customFieldOnSection(Contact::class, 'v1', 'score');
    $fieldV2 = customFieldOnSection(Contact::class, 'v2', 'score');

    $low = Contact::create(['name' => 'Low']);
    $high = Contact::create(['name' => 'High']);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV1->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $low->getKey(),
        $fieldV1->getValueColumn() => 'a-low',
    ]);

    CustomFieldValue::create([
        'custom_field_id' => $fieldV2->getKey(),
        'entity_type' => Contact::class,
        'entity_id' => $high->getKey(),
        $fieldV2->getValueColumn() => 'z-high',
    ]);

    $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::score');

    $orderedNames = Contact::query()
        ->whereIn('id', [$low->getKey(), $high->getKey()])
        ->selectRaw("contacts.*, {$compiled->sql} as resolved", $compiled->bindings)
        ->orderByRaw('resolved asc')
        ->pluck('name');

    expect($orderedNames->all())->toBe(['Low', 'High']);
});

it('degenerates to a single-value whereIn when only one field row exists for the code', function (): void {
    customFieldOn(Contact::class, 'single_version_field');

    $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::single_version_field');

    expect($compiled)->not->toBeNull()
        ->and($compiled->bindings)->toHaveCount(1)
        ->and($compiled->sql)->toContain('in (?)');
});

it('does not leak another tenant\'s value through the widened whereIn', function (): void {
    // The widened id list only ever contains ids for the acting tenant's own
    // custom_fields rows (customFields() is itself tenant-scoped), but the
    // compiler's docblock promises tenant isolation at the CustomFieldValue
    // level too. Same custom_field_id, values owned by two different
    // tenants: acting as tenant 1 must never resolve tenant 2's value.
    config(['custom-fields.features' => FeatureConfigurator::configure()->enable(
        CustomFieldsFeature::SYSTEM_MULTI_TENANCY,
    )]);

    $section = CustomFieldSection::withoutGlobalScopes()->create([
        'entity_type' => Contact::class, 'code' => 'main', 'tenant_id' => 1,
        'name' => 'Main', 'type' => 'section', 'active' => true,
    ]);
    $field = CustomField::withoutGlobalScopes()->create([
        'entity_type' => Contact::class, 'custom_field_section_id' => $section->getKey(), 'tenant_id' => 1,
        'code' => 'ssn', 'name' => 'Ssn', 'type' => 'text', 'active' => true,
    ]);

    $contactA = Contact::create(['name' => 'Tenant 1 Contact']);
    $contactB = Contact::create(['name' => 'Tenant 2 Contact']);

    CustomFieldValue::withoutGlobalScopes()->create([
        'custom_field_id' => $field->getKey(), 'tenant_id' => 1,
        'entity_type' => Contact::class, 'entity_id' => $contactA->getKey(),
        $field->getValueColumn() => 'tenant-1-value',
    ]);
    CustomFieldValue::withoutGlobalScopes()->create([
        'custom_field_id' => $field->getKey(), 'tenant_id' => 2,
        'entity_type' => Contact::class, 'entity_id' => $contactB->getKey(),
        $field->getValueColumn() => 'tenant-2-value',
    ]);

    TenantContextService::setTenantId(1);

    try {
        $compiled = CustomFieldExpressionCompiler::compile(new Contact, 'custom_fields::ssn');

        // Tenant 1 must see its own value on contactA, and must not resolve
        // tenant 2's value even by reading across contactB.
        $values = Contact::query()
            ->whereIn('id', [$contactA->getKey(), $contactB->getKey()])
            ->selectRaw("id, {$compiled->sql} as resolved", $compiled->bindings)
            ->pluck('resolved', 'id');

        expect($values[$contactA->getKey()])->toBe('tenant-1-value')
            ->and($values[$contactB->getKey()])->toBeNull();
    } finally {
        TenantContextService::setTenantId(null);
    }
});
