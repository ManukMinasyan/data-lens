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
use Relaticle\CustomFields\Enums\CustomFieldsFeature;
use Relaticle\CustomFields\FeatureSystem\FeatureConfigurator;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;
use Relaticle\CustomFields\Services\TenantContextService;

beforeEach(function (): void {
    // Model/relationship metadata is cached process-wide; other suites populate
    // it, so clear it here as the other custom-field suites do.
    Cache::flush();
    CacheManager::clear();
    CustomFieldProcessor::clearCache();

    config()->set('data-lens.integrations.custom_fields', true);
    config(['custom-fields.features' => FeatureConfigurator::configure()->enable(
        CustomFieldsFeature::SYSTEM_MULTI_TENANCY,
    )]);
});

afterEach(function (): void {
    TenantContextService::setTenantId(null);
});

function tenantScopedCustomField(int $tenantId, string $code): CustomField
{
    $section = CustomFieldSection::withoutGlobalScopes()->firstOrCreate(
        ['entity_type' => Contact::class, 'code' => 'main', 'tenant_id' => $tenantId],
        ['name' => 'Main', 'type' => 'section', 'active' => true],
    );

    return CustomField::withoutGlobalScopes()->create([
        'entity_type' => Contact::class,
        'custom_field_section_id' => $section->getKey(),
        'tenant_id' => $tenantId,
        'code' => $code,
        'name' => ucfirst($code),
        'type' => 'number',
        'active' => true,
    ]);
}

it('does not aggregate another tenant custom field values', function (): void {
    // Same custom field id, values owned by two different tenants, on records
    // reached through the same relation. Tenant A must never see B's numbers.
    $field = tenantScopedCustomField(1, 'score');

    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $contactA = Contact::create(['name' => 'A', 'user_id' => $userA->getKey()]);
    $contactB = Contact::create(['name' => 'B', 'user_id' => $userB->getKey()]);

    CustomFieldValue::withoutGlobalScopes()->create([
        'custom_field_id' => $field->getKey(), 'tenant_id' => 1,
        'entity_type' => Contact::class, 'entity_id' => $contactA->getKey(),
        'integer_value' => 10,
    ]);
    CustomFieldValue::withoutGlobalScopes()->create([
        'custom_field_id' => $field->getKey(), 'tenant_id' => 2,
        'entity_type' => Contact::class, 'entity_id' => $contactB->getKey(),
        'integer_value' => 999,
    ]);

    TenantContextService::setTenantId(1);

    $columnData = ColumnData::from([
        'field' => 'custom_fields::score',
        'label' => 'Score',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::SUM->value,
    ]);

    $processor = app(CustomFieldProcessor::class);

    expect($processor->getCustomFieldData(new User, $columnData))
        ->not->toBeNull('custom field must resolve, otherwise the sort falls back to a bare column');

    $column = TextColumn::make('score');
    $processor->configureCustomFieldColumn($column, new User, $columnData);

    $alias = 'contacts_custom_field_score_sum_integer_value';
    expect($column->getName())->toBe($alias);

    $query = User::query()->select('users.*');
    $column->applySort($query, 'asc');

    $rows = $query->get()->keyBy('id');

    // Tenant 1 is acting, so tenant 2's value must not be summed anywhere.
    expect((int) $rows[$userA->getKey()]->{$alias})->toBe(10)
        ->and((int) $rows[$userB->getKey()]->{$alias})->toBe(0);
})->group('tenant-scope');

it('keeps the historical custom-field count alias including the value column', function (): void {
    tenantScopedCustomField(1, 'score');
    TenantContextService::setTenantId(1);

    $column = TextColumn::make('score');
    app(CustomFieldProcessor::class)->configureCustomFieldColumn($column, new User, ColumnData::from([
        'field' => 'custom_fields::score',
        'label' => 'Score Count',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::COUNT->value,
    ]));

    expect($column->getName())->toBe('contacts_custom_field_score_count_integer_value');
})->group('tenant-scope');

it('does not constrain by tenant when multi-tenancy is disabled', function (): void {
    config(['custom-fields.features' => FeatureConfigurator::configure()]);

    $field = tenantScopedCustomField(1, 'score');
    $user = User::factory()->create();
    $contact = Contact::create(['name' => 'A', 'user_id' => $user->getKey()]);

    CustomFieldValue::withoutGlobalScopes()->create([
        'custom_field_id' => $field->getKey(), 'tenant_id' => 2,
        'entity_type' => Contact::class, 'entity_id' => $contact->getKey(),
        'integer_value' => 7,
    ]);

    TenantContextService::setTenantId(1);

    $column = TextColumn::make('score');
    app(CustomFieldProcessor::class)->configureCustomFieldColumn($column, new User, ColumnData::from([
        'field' => 'custom_fields::score', 'label' => 'Score', 'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts', 'aggregate_function' => AggregateFunction::SUM->value,
    ]));

    $query = User::query()->select('users.*');
    $column->applySort($query, 'asc');

    expect($query->toSql())->not->toContain('cfv`.`tenant_id');
})->group('tenant-scope');

it('does not constrain when there is no tenant in context', function (): void {
    tenantScopedCustomField(1, 'score');
    TenantContextService::setTenantId(null);

    $column = TextColumn::make('score');
    app(CustomFieldProcessor::class)->configureCustomFieldColumn($column, new User, ColumnData::from([
        'field' => 'custom_fields::score', 'label' => 'Score', 'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts', 'aggregate_function' => AggregateFunction::SUM->value,
    ]));

    $query = User::query()->select('users.*');
    $column->applySort($query, 'asc');

    expect($query->toSql())->not->toContain('cfv`.`tenant_id');
})->group('tenant-scope');
