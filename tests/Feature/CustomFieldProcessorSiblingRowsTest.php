<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Cache;
use Padmission\DataLens\Columns\Table\Aggregate\CustomFieldProcessor;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

beforeEach(function (): void {
    Cache::flush();
    CacheManager::clear();
    CustomFieldProcessor::clearCache();

    config()->set('data-lens.integrations.custom_fields', true);
});

function processorSiblingField(string $sectionCode, string $code): CustomField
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
        'type' => 'number',
        'active' => true,
    ]);
}

it('sums an aggregate column across every sibling field row sharing a code', function (): void {
    $fieldV1 = processorSiblingField('v1', 'score');
    $fieldV2 = processorSiblingField('v2', 'score');

    $user = User::factory()->create();

    $onV1 = Contact::create(['name' => 'On V1', 'user_id' => $user->getKey()]);
    $onV2 = Contact::create(['name' => 'On V2', 'user_id' => $user->getKey()]);

    $onV1->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), 'integer_value' => 10]);
    $onV2->customFieldValues()->create(['custom_field_id' => $fieldV2->getKey(), 'integer_value' => 20]);

    $columnData = ColumnData::from([
        'field' => 'custom_fields::score',
        'label' => 'Score',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::SUM->value,
    ]);

    $column = TextColumn::make('score');
    app(CustomFieldProcessor::class)->configureCustomFieldColumn($column, $user, $columnData);

    $stateUsing = $column->getGetStateUsingCallback();

    expect((int) $stateUsing($user))->toBe(30);
});

it('sorts an aggregate column using the sum from every sibling field row', function (): void {
    $fieldV1 = processorSiblingField('v1', 'score');
    $fieldV2 = processorSiblingField('v2', 'score');

    $lowUser = User::factory()->create();
    $highUser = User::factory()->create();

    $lowContact = Contact::create(['name' => 'Low', 'user_id' => $lowUser->getKey()]);
    $highV1 = Contact::create(['name' => 'High V1', 'user_id' => $highUser->getKey()]);
    $highV2 = Contact::create(['name' => 'High V2', 'user_id' => $highUser->getKey()]);

    // highUser's total (1 + 200 = 201) only exceeds lowUser's (100) once
    // both sibling rows are summed. Reading only the v1 row (the un-widened
    // behaviour) would rank lowUser first instead, so this genuinely
    // discriminates the fix rather than merely tolerating it.
    $lowContact->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), 'integer_value' => 100]);
    $highV1->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), 'integer_value' => 1]);
    $highV2->customFieldValues()->create(['custom_field_id' => $fieldV2->getKey(), 'integer_value' => 200]);

    $columnData = ColumnData::from([
        'field' => 'custom_fields::score',
        'label' => 'Score',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::SUM->value,
    ]);

    $column = TextColumn::make('score');
    app(CustomFieldProcessor::class)->configureCustomFieldColumn($column, new User, $columnData);

    $query = User::query()->select('users.*')->whereIn('id', [$lowUser->getKey(), $highUser->getKey()]);
    $column->applySort($query, 'desc');

    expect($query->pluck('id')->all())->toBe([$highUser->getKey(), $lowUser->getKey()]);
});

it('still sums correctly when only one field row exists for the code (regression)', function (): void {
    $field = processorSiblingField('main', 'points');

    $user = User::factory()->create();
    $contact = Contact::create(['name' => 'Solo', 'user_id' => $user->getKey()]);
    $contact->customFieldValues()->create(['custom_field_id' => $field->getKey(), 'integer_value' => 42]);

    $columnData = ColumnData::from([
        'field' => 'custom_fields::points',
        'label' => 'Points',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::SUM->value,
    ]);

    $column = TextColumn::make('points');
    app(CustomFieldProcessor::class)->configureCustomFieldColumn($column, $user, $columnData);

    $stateUsing = $column->getGetStateUsingCallback();

    expect((int) $stateUsing($user))->toBe(42);
});
