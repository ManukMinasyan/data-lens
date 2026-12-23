<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Padmission\DataLens\Support\CustomFieldExpressionCompiler;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

beforeEach(function (): void {
    Relation::morphMap(['payable_target_a' => PayableTargetA::class]);
});

afterEach(function (): void {
    Relation::morphMap([], false);
});

it('resolves a relationship column through a MorphTo when a morph map alias is registered', function (): void {
    $target = PayableTargetA::create(['name' => 'Aliased Target']);
    $payable = Payable::create(['amount' => 10]);
    // associate() stores the morph-map alias in payeeable_type, exactly as the
    // host application would.
    $payable->payeeable()->associate($target)->save();

    expect($payable->payeeable_type)->toBe('payable_target_a');

    $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);
    $compiled = RelationColumnExpressionCompiler::compile(new Payable, $encoded, 'name');

    $value = Payable::query()
        ->whereKey($payable->getKey())
        ->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)
        ->value('resolved');

    expect($value)->toBe('Aliased Target');
});

it('resolves a custom field through a MorphTo when a morph map alias is registered', function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => PayableTargetA::class, 'code' => 'main'],
        ['name' => 'Main', 'type' => 'section', 'active' => true],
    );

    $field = CustomField::create([
        'entity_type' => PayableTargetA::class,
        'custom_field_section_id' => $section->getKey(),
        'code' => 'branch_note',
        'name' => 'Branch note',
        'type' => 'text',
        'active' => true,
    ]);

    $target = PayableTargetA::create(['name' => 'Target']);
    $payable = Payable::create(['amount' => 10]);
    $payable->payeeable()->associate($target)->save();

    CustomFieldValue::create([
        'custom_field_id' => $field->getKey(),
        'entity_type' => PayableTargetA::class,
        'entity_id' => $target->getKey(),
        $field->getValueColumn() => 'aliased-note',
    ]);

    $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);
    $compiled = CustomFieldExpressionCompiler::compile(new Payable, 'custom_fields::branch_note', $encoded);

    $value = Payable::query()
        ->whereKey($payable->getKey())
        ->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)
        ->value('resolved');

    expect($value)->toBe('aliased-note');
});
