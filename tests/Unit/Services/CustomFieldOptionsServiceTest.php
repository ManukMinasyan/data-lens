<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\CustomFieldOptionsService;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldOption;
use Relaticle\CustomFields\Models\CustomFieldSection;

function optionSiblingField(string $sectionCode, string $code, string $type): CustomField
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

describe('CustomFieldOptionsService', function () {
    beforeEach(function () {
        Cache::flush();
        CacheManager::clear();
        config()->set('data-lens.cache.enabled', true);
        config()->set('data-lens.cache.force_in_local', true);
    });

    afterEach(function () {
        config()->set('data-lens.integrations.custom_fields', false);
    });

    describe('getOptions', function () {
        test('returns empty array when custom fields integration is disabled', function () {
            config()->set('data-lens.integrations.custom_fields', false);

            $options = CustomFieldOptionsService::getOptions(Order::class, 'custom_fields::status');

            expect($options)->toBe([]);
        });

        test('returns empty array for non-custom field', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $options = CustomFieldOptionsService::getOptions(Order::class, 'regular_field');

            expect($options)->toBe([]);
        });

        test('returns empty array for standard database field', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $options = CustomFieldOptionsService::getOptions(Order::class, 'status');

            expect($options)->toBe([]);
        });

        test('handles display format custom field name', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            // Should normalize custom_fields__ to custom_fields:: internally
            $options = CustomFieldOptionsService::getOptions(Order::class, 'custom_fields__test_field');

            // Should return empty because the model doesn't implement HasCustomFields
            expect($options)->toBe([]);
        });

        test('handles relationship prefixed custom field gracefully', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            // Should handle relationship prefix without crashing
            $options = CustomFieldOptionsService::getOptions(Order::class, 'customer.custom_fields::field');

            expect($options)->toBe([]);
        });
    });

    describe('caching behavior', function () {
        test('caches results for same model and field', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            // First call
            $options1 = CustomFieldOptionsService::getOptions(Order::class, 'custom_fields::test');

            // Second call with same parameters should use cache
            $options2 = CustomFieldOptionsService::getOptions(Order::class, 'custom_fields::test');

            expect($options1)->toBe($options2)
                ->and($options1)->toBe([]);
        });
    });

    describe('getTextSuggestions', function () {
        test('reads suggestion values on the reporting connection', function () {
            config()->set('data-lens.integrations.custom_fields', true);
            config()->set('database.connections.reporting_replica', config('database.connections.testing'));
            config()->set('data-lens.db_connection', 'reporting_replica');
            optionSiblingField('reporting', 'region', 'text');
            $valueQueryConnections = [];
            DB::listen(function (QueryExecuted $query) use (&$valueQueryConnections): void {
                if (str_contains($query->sql, 'custom_field_values')) {
                    $valueQueryConnections[] = $query->connectionName;
                }
            });

            CustomFieldOptionsService::getTextSuggestions(Contact::class, 'custom_fields::region');

            expect($valueQueryConnections)->toBe(['reporting_replica']);
        });

        test('returns empty array when custom fields integration is disabled', function () {
            config()->set('data-lens.integrations.custom_fields', false);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(Order::class, 'custom_fields::notes');

            expect($suggestions)->toBe([]);
        });

        test('returns empty array for non-custom field', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(Order::class, 'regular_field');

            expect($suggestions)->toBe([]);
        });

        test('returns empty array for standard database field', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(Order::class, 'notes');

            expect($suggestions)->toBe([]);
        });

        test('handles display format custom field name', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(Order::class, 'custom_fields__notes');

            expect($suggestions)->toBe([]);
        });

        test('respects search term parameter', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(
                Order::class,
                'custom_fields::notes',
                'search'
            );

            expect($suggestions)->toBe([]);
        });

        test('respects limit parameter', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(
                Order::class,
                'custom_fields::notes',
                null,
                5
            );

            expect($suggestions)->toBe([]);
        });

        test('includes distinct values from every sibling field row sharing a code', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $sectionV1 = CustomFieldSection::create([
                'entity_type' => Contact::class, 'code' => 'v1', 'name' => 'V1', 'type' => 'section', 'active' => true,
            ]);
            $sectionV2 = CustomFieldSection::create([
                'entity_type' => Contact::class, 'code' => 'v2', 'name' => 'V2', 'type' => 'section', 'active' => true,
            ]);

            $fieldV1 = CustomField::create([
                'entity_type' => Contact::class, 'custom_field_section_id' => $sectionV1->getKey(),
                'code' => 'city', 'name' => 'City', 'type' => 'text', 'active' => true,
            ]);
            $fieldV2 = CustomField::create([
                'entity_type' => Contact::class, 'custom_field_section_id' => $sectionV2->getKey(),
                'code' => 'city', 'name' => 'City', 'type' => 'text', 'active' => true,
            ]);

            $onV1 = Contact::create(['name' => 'On V1']);
            $onV2 = Contact::create(['name' => 'On V2']);

            $onV1->customFieldValues()->create(['custom_field_id' => $fieldV1->getKey(), $fieldV1->getValueColumn() => 'Boston']);
            $onV2->customFieldValues()->create(['custom_field_id' => $fieldV2->getKey(), $fieldV2->getValueColumn() => 'Chicago']);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(Contact::class, 'custom_fields::city');

            expect($suggestions)->toContain('Boston')
                ->and($suggestions)->toContain('Chicago');
        });

        test('still returns the single value when only one field row exists for the code (regression)', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $section = CustomFieldSection::create([
                'entity_type' => Contact::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true,
            ]);
            $field = CustomField::create([
                'entity_type' => Contact::class, 'custom_field_section_id' => $section->getKey(),
                'code' => 'single_version_city', 'name' => 'City', 'type' => 'text', 'active' => true,
            ]);

            $contact = Contact::create(['name' => 'Solo']);
            $contact->customFieldValues()->create(['custom_field_id' => $field->getKey(), $field->getValueColumn() => 'Denver']);

            $suggestions = CustomFieldOptionsService::getTextSuggestions(Contact::class, 'custom_fields::single_version_city');

            expect($suggestions)->toBe(['Denver']);
        });
    });

    describe('getOptions with sibling rows', function () {
        test('dedupes single-choice options by name across sibling field rows', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $fieldV1 = optionSiblingField('v1', 'program', 'select');
            $fieldV2 = optionSiblingField('v2', 'program', 'select');

            CustomFieldOption::create(['custom_field_id' => $fieldV1->getKey(), 'name' => 'Rapid Rehousing']);
            CustomFieldOption::create(['custom_field_id' => $fieldV1->getKey(), 'name' => 'Prevention']);
            CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Rapid Rehousing']);
            CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Street Outreach']);

            $options = CustomFieldOptionsService::getOptions(Contact::class, 'custom_fields::program');

            // "Rapid Rehousing" exists once per sibling row (two distinct
            // option ids) but must appear exactly once in the offered list.
            expect(array_values($options))->toEqualCanonicalizing(['Rapid Rehousing', 'Prevention', 'Street Outreach']);
        });

        test('dedupes multi-choice options by name across sibling field rows', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $fieldV1 = optionSiblingField('v1', 'tags', 'multi-select');
            $fieldV2 = optionSiblingField('v2', 'tags', 'multi-select');

            CustomFieldOption::create(['custom_field_id' => $fieldV1->getKey(), 'name' => 'Veteran']);
            CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Veteran']);
            CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Chronic']);

            $options = CustomFieldOptionsService::getOptions(Contact::class, 'custom_fields::tags');

            expect(array_values($options))->toEqualCanonicalizing(['Veteran', 'Chronic']);
        });

        test('still returns options from a single field row unaffected (regression)', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $field = optionSiblingField('main', 'single_version_program', 'select');

            CustomFieldOption::create(['custom_field_id' => $field->getKey(), 'name' => 'Only Option']);

            $options = CustomFieldOptionsService::getOptions(Contact::class, 'custom_fields::single_version_program');

            expect(array_values($options))->toBe(['Only Option']);
        });
    });

    describe('expandOptionIdsAcrossSiblings', function () {
        test('expands a selected single-choice option id to every sibling option id sharing its name', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $fieldV1 = optionSiblingField('v1', 'program', 'select');
            $fieldV2 = optionSiblingField('v2', 'program', 'select');

            $optionV1 = CustomFieldOption::create(['custom_field_id' => $fieldV1->getKey(), 'name' => 'Rapid Rehousing']);
            $optionV2 = CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Rapid Rehousing']);
            $unrelated = CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Prevention']);

            $expanded = CustomFieldOptionsService::expandOptionIdsAcrossSiblings(
                [$fieldV1->getKey(), $fieldV2->getKey()],
                [$optionV1->getKey()],
            );

            expect($expanded)->toEqualCanonicalizing([$optionV1->getKey(), $optionV2->getKey()])
                ->and($expanded)->not->toContain($unrelated->getKey());
        });

        test('expands a selected multi-choice option id to every sibling option id sharing its name', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $fieldV1 = optionSiblingField('v1', 'tags', 'multi-select');
            $fieldV2 = optionSiblingField('v2', 'tags', 'multi-select');

            $optionV1 = CustomFieldOption::create(['custom_field_id' => $fieldV1->getKey(), 'name' => 'Veteran']);
            $optionV2 = CustomFieldOption::create(['custom_field_id' => $fieldV2->getKey(), 'name' => 'Veteran']);

            $expanded = CustomFieldOptionsService::expandOptionIdsAcrossSiblings(
                [$fieldV1->getKey(), $fieldV2->getKey()],
                [$optionV1->getKey()],
            );

            expect($expanded)->toEqualCanonicalizing([$optionV1->getKey(), $optionV2->getKey()]);
        });

        test('returns the same id unchanged when only one field row exists for the code (regression)', function () {
            config()->set('data-lens.integrations.custom_fields', true);

            $field = optionSiblingField('main', 'single_version_program', 'select');
            $option = CustomFieldOption::create(['custom_field_id' => $field->getKey(), 'name' => 'Only Option']);

            $expanded = CustomFieldOptionsService::expandOptionIdsAcrossSiblings(
                [$field->getKey()],
                [$option->getKey()],
            );

            expect($expanded)->toBe([$option->getKey()]);
        });

        test('returns the selected ids unchanged when no matching option name is found', function () {
            $expanded = CustomFieldOptionsService::expandOptionIdsAcrossSiblings([1, 2], [999]);

            expect($expanded)->toBe([999]);
        });
    });
});
