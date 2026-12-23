<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\AggregateFilterExpressionContent;
use Padmission\DataLens\Filters\Table\Strategies\AggregateFilterStrategy;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);

    // AggregateExpressionBuilder::resolveModelType() qualifies entity_type
    // through Relation::morphMap() when one is registered, matching how
    // Eloquent itself resolves a MorphMany's stored entity_type. Registering
    // one here (as most host apps do) keeps both sides consistent without
    // hand-computing what the package's internal resolution would produce.
    Relation::morphMap(['contact' => Contact::class]);
});

afterEach(function (): void {
    Relation::morphMap([], merge: false);
});

function aggregateSiblingField(string $sectionCode, string $code): CustomField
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

it('AggregateFilterStrategy sums a relationship custom field across every sibling row', function (): void {
    $fieldV1 = aggregateSiblingField('v1', 'score');
    $fieldV2 = aggregateSiblingField('v2', 'score');

    $userWithBothVersions = User::factory()->create();
    $userWithOneVersion = User::factory()->create();

    $onV1 = Contact::create(['name' => 'On V1', 'user_id' => $userWithBothVersions->getKey()]);
    $onV2 = Contact::create(['name' => 'On V2', 'user_id' => $userWithBothVersions->getKey()]);
    $onlyV1 = Contact::create(['name' => 'Only V1', 'user_id' => $userWithOneVersion->getKey()]);

    $onV1->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), 'integer_value' => 10]);
    $onV2->customFieldValues()->create(['custom_field_id' => $fieldV2->getKey(), 'integer_value' => 20]);
    $onlyV1->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), 'integer_value' => 5]);

    $filterData = new AggregateFilterExpressionContent(
        relationship: 'contacts',
        field: 'custom_fields::score',
        operator: 'greater_than',
        value: 25,
        aggregateFunction: 'SUM',
    );

    $filter = new AggregateFilterExpression('aggregate_expression', $filterData);

    $strategy = new AggregateFilterStrategy;
    $results = $strategy
        ->apply(User::query(), $filter, User::class)
        ->get();

    // Only the sum of every sibling row (10 + 20 = 30) clears the > 25
    // threshold; the single-version user's sum of 5 does not.
    expect($results->pluck('id')->all())->toBe([$userWithBothVersions->getKey()]);
});

it('AggregateFilterStrategy still sums correctly when only one field row exists for the code (regression)', function (): void {
    $field = aggregateSiblingField('main', 'points');

    $userAboveThreshold = User::factory()->create();
    $userBelowThreshold = User::factory()->create();

    $high = Contact::create(['name' => 'High', 'user_id' => $userAboveThreshold->getKey()]);
    $low = Contact::create(['name' => 'Low', 'user_id' => $userBelowThreshold->getKey()]);

    $high->customFieldValues()->create(['custom_field_id' => $field->getKey(), 'integer_value' => 100]);
    $low->customFieldValues()->create(['custom_field_id' => $field->getKey(), 'integer_value' => 1]);

    $filterData = new AggregateFilterExpressionContent(
        relationship: 'contacts',
        field: 'custom_fields::points',
        operator: 'greater_than',
        value: 25,
        aggregateFunction: 'SUM',
    );

    $filter = new AggregateFilterExpression('aggregate_expression', $filterData);

    $strategy = new AggregateFilterStrategy;
    $results = $strategy
        ->apply(User::query(), $filter, User::class)
        ->get();

    expect($results->pluck('id')->all())->toBe([$userAboveThreshold->getKey()]);
});
