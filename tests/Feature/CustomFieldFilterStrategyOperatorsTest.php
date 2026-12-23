<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Filters\Table\Strategies\CustomFieldFilterStrategy;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $values  Contact name => stored value
 * @param  array<string, mixed>  $condition
 * @return array<int, string> Names of the matching contacts
 */
function customFieldMatches(string $type, array $values, array $condition): array
{
    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => Contact::class, 'code' => 'main'],
        ['name' => 'Main', 'type' => 'section', 'active' => true],
    );

    $field = CustomField::create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $section->getKey(),
        'code' => 'answer',
        'name' => 'Answer',
        'type' => $type,
        'active' => true,
    ]);

    foreach ($values as $name => $value) {
        CustomFieldValue::create([
            'custom_field_id' => $field->getKey(),
            'entity_type' => Contact::class,
            'entity_id' => Contact::create(['name' => $name])->getKey(),
            $field->getValueColumn() => $value,
        ]);
    }

    $filter = new FieldExpression('field_expression', new FieldExpressionContent(...['field' => 'custom_fields::answer', ...$condition]));

    return (new CustomFieldFilterStrategy)
        ->apply(Contact::query(), $filter, Contact::class)
        ->orderBy('name')
        ->pluck('name')
        ->all();
}

it('applies each condition the way the column strategies do', function (string $type, array $values, array $condition, array $expected): void {
    expect(customFieldMatches($type, $values, $condition))->toBe($expected);
})->with([
    'date on or before' => ['date', ['a' => '2026-03-14', 'b' => '2026-03-15', 'c' => '2026-03-16'], ['operator' => 'on_or_before', 'value' => '2026-03-15'], ['a', 'b']],
    'date on or after' => ['date', ['a' => '2026-03-14', 'b' => '2026-03-15', 'c' => '2026-03-16'], ['operator' => 'on_or_after', 'value' => '2026-03-15'], ['b', 'c']],
    'date between' => ['date', ['a' => '2026-03-14', 'b' => '2026-03-15', 'c' => '2026-03-16'], ['operator' => 'between', 'valueStart' => '2026-03-14', 'valueEnd' => '2026-03-15'], ['a', 'b']],
    'date not between' => ['date', ['a' => '2026-03-14', 'b' => '2026-03-15', 'c' => '2026-03-16'], ['operator' => 'not_between', 'valueStart' => '2026-03-14', 'valueEnd' => '2026-03-15'], ['c']],
    'date in the last' => ['date', ['a' => now()->subDays(3)->toDateString(), 'b' => now()->subDays(30)->toDateString()], ['operator' => 'in_the_last', 'value' => '7', 'dateUnit' => 'days'], ['a']],
    'date-time equals ignores the time' => ['date-time', ['a' => '2026-03-15 09:30:00', 'b' => '2026-03-16 10:00:00'], ['operator' => 'equals', 'value' => '2026-03-15'], ['a']],
    'date-time before' => ['date-time', ['a' => '2026-03-15 09:30:00', 'b' => '2026-03-16 10:00:00'], ['operator' => 'before', 'value' => '2026-03-16'], ['a']],
    'number between' => ['number', ['a' => 5, 'b' => 15, 'c' => 25], ['operator' => 'between', 'valueStart' => '10', 'valueEnd' => '20'], ['b']],
    'number not between' => ['number', ['a' => 5, 'b' => 15, 'c' => 25], ['operator' => 'not_between', 'valueStart' => '10', 'valueEnd' => '20'], ['a', 'c']],
    'text does not contain' => ['text', ['a' => 'Oak Street', 'b' => 'Elm Street'], ['operator' => 'not_contains', 'value' => 'Oak'], ['b']],
    'text equals' => ['text', ['a' => 'Oak', 'b' => 'Elm'], ['operator' => 'equals', 'value' => 'Oak'], ['a']],
    'number at least' => ['number', ['a' => 5, 'b' => 15], ['operator' => 'greater_than_or_equal', 'value' => '15'], ['b']],
    'yes/no is true' => ['toggle', ['a' => true, 'b' => false], ['operator' => 'is_true'], ['a']],
]);

it('matches the previous calendar month for last month on the 31st', function (): void {
    Carbon::setTestNow('2026-03-31 12:00:00');

    expect(customFieldMatches('date', ['a' => '2026-01-31', 'b' => '2026-02-01', 'c' => '2026-02-28', 'd' => '2026-03-01'], ['operator' => 'last_month']))->toBe(['b', 'c']);
});

it('looks up the custom field once per request however often the filter is applied', function (): void {
    customFieldMatches('text', ['a' => 'Oak'], ['operator' => 'equals', 'value' => 'Oak']);

    $filter = new FieldExpression('field_expression', new FieldExpressionContent(field: 'custom_fields::answer', operator: 'equals', value: 'Oak'));
    DB::enableQueryLog();

    foreach (range(1, 3) as $ignored) {
        (new CustomFieldFilterStrategy)->apply(Contact::query(), $filter, Contact::class)->get();
    }

    $lookups = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "custom_fields"') || str_contains($query['query'], 'from `custom_fields`'));

    expect($lookups)->toHaveCount(0);
});

it('looks the custom field up again for another tenant and after each queued job', function (): void {
    customFieldMatches('text', ['a' => 'Oak'], ['operator' => 'equals', 'value' => 'Oak']);

    $strategy = new class extends CustomFieldFilterStrategy
    {
        /**
         * @return array<int, int|string>
         */
        public function idsFor(string $tenantId): array
        {
            return self::customFieldRows(Contact::class, 'answer', $tenantId)['ids'];
        }
    };

    DB::enableQueryLog();

    $strategy->idsFor('1');
    $strategy->idsFor('1');
    $strategy->idsFor('2');
    app()->forgetScopedInstances();
    $strategy->idsFor('1');

    $lookups = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "custom_fields"') || str_contains($query['query'], 'from `custom_fields`'));

    expect($lookups)->toHaveCount(3);
});
