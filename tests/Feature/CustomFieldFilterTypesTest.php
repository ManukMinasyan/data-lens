<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\Allowlist\ModelFilterAllowlist;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('data-lens.integrations.custom_fields', true);
    CacheManager::clear();
});

function contactCustomField(string $code, string $type, array $attributes = []): CustomField
{
    $section = CustomFieldSection::firstOrCreate(
        ['entity_type' => Contact::class, 'code' => 'main'],
        ['name' => 'Main', 'type' => 'section', 'active' => true],
    );

    return CustomField::create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $section->getKey(),
        'code' => $code,
        'name' => ucfirst(str_replace('_', ' ', $code)),
        'type' => $type,
        'active' => true,
        ...$attributes,
    ]);
}

it('resolves custom field types by the keys custom-fields registers', function (string $type, FilterType $expected): void {
    $code = 'answer_' . str_replace('-', '_', $type);
    contactCustomField($code, $type);

    expect(FilterTypeResolver::resolve("custom_fields::{$code}", Contact::class))->toBe($expected);
})->with([
    'date-time' => ['date-time', FilterType::DATE],
    'date' => ['date', FilterType::DATE],
    'currency' => ['currency', FilterType::NUMBER],
    'toggle' => ['toggle', FilterType::BOOLEAN],
    'radio' => ['radio', FilterType::SELECT],
    'multi-select stays text' => ['multi-select', FilterType::TEXT],
    'checkbox-list stays text' => ['checkbox-list', FilterType::TEXT],
]);

it('offers only custom fields every filter strategy reads correctly', function (): void {
    contactCustomField('nickname', 'text');
    contactCustomField('met_at', 'date-time');
    contactCustomField('stage', 'select');
    contactCustomField('tags', 'multi-select');
    contactCustomField('interests', 'checkbox-list');
    DB::table('custom_fields')->where('id', contactCustomField('ssn', 'text')->getKey())->update(['settings' => json_encode(['encrypted' => true])]);
    contactCustomField('owner', 'select', ['lookup_type' => Contact::class]);

    $allowlist = new class extends ModelFilterAllowlist
    {
        public function model(): string
        {
            return Contact::class;
        }

        protected function fieldNames(string $model): array
        {
            return ['name'];
        }

        protected function includesCustomFields(string $model): bool
        {
            return true;
        }

        public function relationships(): array
        {
            return [];
        }
    };

    expect(array_keys($allowlist->fields(Contact::class)))->toEqualCanonicalizing([
        'name',
        'custom_fields::nickname',
        'custom_fields::met_at',
        'custom_fields::stage',
    ])->and(array_keys($allowlist->operators(Contact::class, 'custom_fields::met_at')))
        ->toContain('before', 'on_or_before', 'between', 'in_the_last')
        ->not->toContain('is_null');
});
