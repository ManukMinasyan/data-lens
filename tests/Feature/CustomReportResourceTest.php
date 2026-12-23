<?php

use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Padmission\DataLens\Builder\FilterTreeConverter;
use Padmission\DataLens\Builder\OriginalChangedSinceCopy;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportInspector;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\CreateCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\EditCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as HostCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\SubclassedRelationModel;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataContainer;
use Spatie\LaravelData\Transformers\EnumTransformer;

test('can render the list custom reports page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(ListCustomReports::class)
        ->assertSuccessful()
        ->assertSee('Custom Reports');
});

test('can render the create custom report page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CreateCustomReport::class)
        ->assertSuccessful()
        ->assertSee('Custom Reports');
});

test('validates required fields when creating through Livewire', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CreateCustomReport::class)
        ->fillForm([
            'name' => '',
            'data_model' => '',
        ])
        ->call('create')
        ->assertHasFormErrors([
            'name' => 'required',
            'data_model' => 'required',
        ]);
})->skip('Filament v4 Select component validation requires options to be available during form validation. ModelService::getAllModels() returns empty in test environment as it looks for models in app_path() which doesn\'t exist in tests.');

test('validates that columns are required through Livewire', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CreateCustomReport::class)
        ->fillForm([
            'name' => 'Test Report',
            'data_model' => User::class,
            'columns' => [],
            'users' => [],
        ])
        ->call('create')
        ->assertHasFormErrors([
            'columns' => 'required',
        ]);
})->skip('Same issue as above - Filament v4 Select validation requires options during form validation. Additionally, the fillForm method might have changed in v4.');

test('can test form field reactivity in Livewire', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test(CreateCustomReport::class);

    $component->set('data.data_model', User::class);

    expect($component->get('data.data_model'))->toBe(User::class);

    $component->set('data.name', 'Reactive Test Report');
    expect($component->get('data.name'))->toBe('Reactive Test Report');
});

test('shows the columns and filters tabs only once a data model is chosen', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(CreateCustomReport::class)
        ->assertSchemaComponentHidden('columns::data::tab', 'form')
        ->assertSchemaComponentHidden('filters::data::tab', 'form')
        ->set('data.data_model', User::class)
        ->assertSchemaComponentVisible('columns::data::tab', 'form')
        ->assertSchemaComponentVisible('filters::data::tab', 'form');
});

test('can list existing custom reports through Livewire', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'name' => 'Report for Listing Test',
        'creator_id' => $user->id,
    ]);

    Livewire::test(ListCustomReports::class)
        ->assertSuccessful()
        ->assertSee('Report for Listing Test')
        ->assertSee('User');
});

test('can open edit modal successfully', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'name' => 'Test Report for Edit',
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
        'filters' => [
            [
                'type' => 'filter_group',
                'data' => [
                    'expressions' => [
                        [
                            'type' => 'field_expression',
                            'data' => [
                                'field' => 'name',
                                'operator' => 'equals',
                                'value' => 'Test User',
                                'label' => null,
                                'settings' => [],
                                'value_end' => null,
                                'value_start' => null,
                            ],
                        ],
                    ],
                    'logic_operator' => 'and',
                ],
            ],
        ],
    ]);

    Livewire::test(EditCustomReport::class, [
        'record' => $report->id,
    ])
        ->assertSuccessful()
        ->assertSee('Test Report for Edit');
});

test('can open edit modal with aggregate filters', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'name' => 'Test Report with Aggregate Filters',
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ['field' => 'incomes.annual_income', 'label' => 'Annual Income', 'type' => ColumnType::MONEY->value],
        ],
        'filters' => [
            [
                'type' => 'filter_group',
                'data' => [
                    'expressions' => [
                        [
                            'type' => 'aggregate_expression',
                            'data' => [
                                'type' => 'aggregate',
                                'field' => 'annual_income',
                                'value' => '50000',
                                'fields' => [],
                                'operator' => 'greater_than_or_equal',
                                'settings' => [],
                                'value_end' => null,
                                'value_start' => null,
                                'relationship' => 'incomes',
                                'aggregate_function' => 'sum',
                                'child_relationship' => null,
                                'parent_relationship' => null,
                                'third_level_relationship' => null,
                            ],
                        ],
                    ],
                    'logic_operator' => 'and',
                ],
            ],
        ],
    ]);

    // Test that the edit page loads successfully with aggregate filters
    Livewire::test(EditCustomReport::class, [
        'record' => $report->id,
    ])
        ->assertSuccessful()
        ->assertSee('Test Report with Aggregate Filters')
        ->assertSee('Filters'); // The filters section should be visible

    // Verify the report was saved with aggregate filters
    $savedReport = CustomReport::find($report->id);
    expect($savedReport->filters)->toBeInstanceOf(DataCollection::class)
        ->and($savedReport->filters)->toHaveCount(1);

    $filterGroup = $savedReport->filters[0];
    expect($filterGroup->type)->toBe('filter_group')
        ->and($filterGroup->data->expressions)->toHaveCount(1);

    $aggregateExpression = $filterGroup->data->expressions[0];
    expect($aggregateExpression->type)->toBe('aggregate_expression')
        ->and($aggregateExpression->data->aggregateFunction)->toBe('sum')
        ->and($aggregateExpression->data->value)->toBe('50000')
        ->and($aggregateExpression->data->relationship)->toBe('incomes')
        ->and($aggregateExpression->data->field)->toBe('annual_income')
        ->and($aggregateExpression->data->operator)->toBe('greater_than_or_equal');
});

test('keeps an aggregate column over a relation subclass with no alias when the report is edited', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => SubclassedRelationModel::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
            ['field' => 'id', 'label' => 'Users', 'type' => ColumnType::NUMBER->value, 'relationship' => 'users', 'aggregate_function' => 'count', 'classification' => 'aggregate'],
        ],
    ]);

    $component = Livewire::test(EditCustomReport::class, ['record' => $report->id]);

    $usersColumn = collect($component->get('data.columns'))->firstWhere('relationship', 'users');

    expect($usersColumn)->toMatchArray(['field' => 'id', 'label' => 'Users', 'aggregate_function' => 'count']);

    $component->call('save');

    expect(collect($component->errors()->keys())->filter(fn (string $key): bool => str_starts_with($key, 'data.columns'))->all())->toBe([]);
});

test('can duplicate a report', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $originalReport = CustomReport::factory()->create([
        'name' => 'Original Report',
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
        'filters' => [
            [
                'type' => 'filter_group',
                'data' => [
                    'expressions' => [
                        [
                            'type' => 'field_expression',
                            'data' => [
                                'field' => 'name',
                                'operator' => 'equals',
                                'value' => 'Test User',
                                'label' => null,
                                'settings' => [],
                                'value_end' => null,
                                'value_start' => null,
                            ],
                        ],
                    ],
                    'logic_operator' => 'and',
                ],
            ],
        ],
    ]);

    $component = Livewire::test(ListCustomReports::class)
        ->assertSuccessful();

    // Simulate calling the replicate action from table
    $component->callTableAction('replicate', $originalReport);

    // Verify a new report was created
    $duplicatedReport = CustomReport::where('name', 'Original Report (Copy)')->first();

    expect($duplicatedReport)->not->toBeNull()
        ->and($duplicatedReport->name)->toBe('Original Report (Copy)')
        ->and($duplicatedReport->creator_id)->toBe($user->id)
        ->and($duplicatedReport->data_model)->toBe($originalReport->data_model)
        ->and($duplicatedReport->id)->not->toBe($originalReport->id)
        ->and($duplicatedReport->api_uuid)->not->toBe($originalReport->api_uuid)
        ->and($duplicatedReport->columns)->toEqual($originalReport->columns);

    // Filters contain auto-generated UUIDs that change during duplication
    // so we compare the semantic content (expressions, operators) not exact equality
    expect($duplicatedReport->filters)->toHaveCount(count($originalReport->filters));
    $originalFilterData = $originalReport->filters[0]->data;
    $duplicatedFilterData = $duplicatedReport->filters[0]->data;
    expect($duplicatedFilterData->expressions)->toHaveCount(count($originalFilterData->expressions));
    expect($duplicatedFilterData->logicOperator)->toEqual($originalFilterData->logicOperator);
});

test('a duplicate belongs only to the user who made it', function () {
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);

    $creator = User::factory()->create();
    $recipient = User::factory()->create();
    $otherRecipient = User::factory()->create();

    $originalReport = CustomReport::factory()->createQuietly([
        'name' => 'Shared Report',
        'creator_id' => $creator->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
        'shared_with_tenant' => true,
        'tenant_share_announced_at' => now(),
        'api_uuid' => '7d3f6c2e-9b1a-4f0e-8c5d-2a6b1e4f9c30',
        'settings' => [
            'filters' => ['global_logic_operator' => 'or'],
            'api' => [
                'enabled' => true,
                'auth_type' => 'api_key',
                'api_key' => hash('sha256', 'secret-key'),
                'api_key_expires_at' => null,
            ],
        ],
    ]);
    $originalReport->users()->attach([$recipient->id, $otherRecipient->id]);

    $this->actingAs($recipient);

    Livewire::test(ListCustomReports::class)
        ->callTableAction('replicate', $originalReport);

    $duplicatedReport = CustomReport::where('name', 'Shared Report (Copy)')->firstOrFail();

    expect($duplicatedReport->creator_id)->toBe($recipient->id)
        ->and($duplicatedReport->users()->count())->toBe(0)
        ->and($duplicatedReport->shared_with_tenant)->toBeFalse()
        ->and($duplicatedReport->tenant_share_announced_at)->toBeNull()
        ->and($duplicatedReport->getApiSettings()->enabled)->toBeFalse()
        ->and($duplicatedReport->getApiSettings()->hasApiKey())->toBeFalse()
        ->and($duplicatedReport->settings->api)->toBeNull()
        ->and($duplicatedReport->settings->filters->globalLogicOperator->value)->toBe('or')
        ->and($duplicatedReport->api_uuid)->toBeString()->not->toBe('7d3f6c2e-9b1a-4f0e-8c5d-2a6b1e4f9c30');

    $originalReport->refresh();

    expect($originalReport->creator_id)->toBe($creator->id)
        ->and($originalReport->shared_with_tenant)->toBeTrue()
        ->and($originalReport->getApiSettings()->enabled)->toBeTrue()
        ->and($originalReport->hasValidApiKey('secret-key'))->toBeTrue()
        ->and($originalReport->api_uuid)->toBe('7d3f6c2e-9b1a-4f0e-8c5d-2a6b1e4f9c30')
        ->and($originalReport->users()->pluck('user_id')->all())->toEqualCanonicalizing([$recipient->id, $otherRecipient->id]);
});

test('a duplicate is shared with the tenant when every new report is', function () {
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.auto_share_with_tenant', true);

    $user = User::factory()->create();
    $originalReport = CustomReport::factory()->createQuietly([
        'name' => 'Private Report',
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
        'shared_with_tenant' => false,
    ]);

    $this->actingAs($user);

    Livewire::test(ListCustomReports::class)
        ->callTableAction('replicate', $originalReport);

    expect(CustomReport::where('name', 'Private Report (Copy)')->firstOrFail()->shared_with_tenant)->toBeTrue()
        ->and($originalReport->refresh()->shared_with_tenant)->toBeFalse();
});

test('duplicate report excludes sensitive fields', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $originalReport = CustomReport::factory()->create([
        'name' => 'Report to Duplicate',
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value],
        ],
    ]);

    $originalId = $originalReport->id;
    $originalApiUuid = $originalReport->api_uuid;
    $originalCreatedAt = $originalReport->created_at;
    $originalUpdatedAt = $originalReport->updated_at;

    $component = Livewire::test(ListCustomReports::class)
        ->assertSuccessful();

    // Simulate calling the replicate action from table
    $component->callTableAction('replicate', $originalReport);

    // Verify sensitive fields were not copied
    $duplicatedReport = CustomReport::where('name', 'Report to Duplicate (Copy)')->first();

    expect($duplicatedReport)->not->toBeNull()
        ->and($duplicatedReport->id)->not->toBe($originalId)
        ->and($duplicatedReport->api_uuid)->not->toBe($originalApiUuid)
        ->and($duplicatedReport->created_at)->not->toBe($originalCreatedAt)
        ->and($duplicatedReport->updated_at)->not->toBe($originalUpdatedAt);
});

function parityColumn(string $field, string $label, ?string $relationship, string $classification = 'simple', array $extra = []): array
{
    return [
        'field' => $field,
        'label' => $label,
        'type' => 'text',
        'classification' => $classification,
        'relationship' => $relationship,
        'format' => [],
        ...$extra,
    ];
}

function parityFilters(string $field, string $value): array
{
    return [[
        'type' => 'filter_group',
        'data' => [
            'logic_operator' => 'and',
            'expressions' => [[
                'type' => 'field_expression',
                'data' => [
                    'field' => $field,
                    'operator' => 'equals',
                    'value' => $value,
                    'label' => null,
                    'settings' => [],
                    'date_unit' => null,
                    'value_end' => null,
                    'date_value' => null,
                    'value_field' => null,
                    'value_start' => null,
                    'value_source' => null,
                    'value_dynamic' => null,
                    'date_value_end' => null,
                    'date_value_start' => null,
                ],
            ]],
        ],
        'order' => null,
    ]];
}

function parityCreateThroughCreatePage(string $name, string $model, array $columns, array $filters): CustomReport
{
    $page = Livewire::test(CreateCustomReport::class)
        ->fillForm(['name' => $name, 'data_model' => $model, 'columns' => $columns, 'filters' => $filters]);

    foreach ($columns as $index => $column) {
        foreach (['field', 'label', 'type'] as $key) {
            $page->set("data.columns.{$index}.{$key}", $column[$key]);
        }
    }

    $page->call('create')->assertHasNoFormErrors();

    return CustomReport::query()->where('name', $name)->firstOrFail();
}

function parityWithoutIds(array $value): array
{
    $withoutIds = collect($value)
        ->except('id')
        ->map(fn (mixed $item): mixed => is_array($item) ? parityWithoutIds($item) : $item)
        ->all();

    if (! array_is_list($withoutIds)) {
        ksort($withoutIds);
    }

    return $withoutIds;
}

function parityWithoutBlanks(array $value): array
{
    return collect($value)
        ->reject(fn (mixed $item): bool => $item === null || $item === [])
        ->map(fn (mixed $item): mixed => is_array($item) ? parityWithoutBlanks($item) : $item)
        ->all();
}

function parityStoredColumns(CustomReport $report): array
{
    return json_decode($report->getRawOriginal('columns'), true);
}

function parityStoredFilters(CustomReport $report): array
{
    return json_decode($report->getRawOriginal('filters'), true);
}

function parityResetDataContainer(): void
{
    $property = new ReflectionProperty(DataContainer::class, 'instance');
    $property->setValue(null, (new ReflectionClass(DataContainer::class))->newInstanceWithoutConstructor());
}

dataset('report parity shapes', [
    'first and second level relationships' => fn () => [
        Post::class,
        [
            parityColumn('title', 'Title', null),
            parityColumn('name', 'Author', 'user'),
            parityColumn('name', 'Country', 'user.country'),
        ],
        parityFilters('title', 'A'),
        'user.country',
    ],
    'morph target' => fn () => [
        Payable::class,
        [
            parityColumn('name', 'Payee', RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class)),
            parityColumn('amount', 'Amount', null),
        ],
        [],
        RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class),
    ],
    'aggregate column' => fn () => [
        User::class,
        [
            parityColumn('name', 'Name', null),
            parityColumn('id', 'Posts', 'posts', 'aggregate', ['type' => 'number', 'aggregate_function' => 'count']),
        ],
        parityFilters('name', 'A'),
        'posts',
    ],
]);

describe('edit slideover parity with the create page', function () {
    beforeEach(function () {
        app()->setBasePath(dirname(__DIR__, 2));
        Filament::setCurrentPanel(Filament::getPanel('test'));
        config([
            'data.transformers' => [BackedEnum::class => EnumTransformer::class],
            'data.casts' => [
                DateTimeInterface::class => DateTimeInterfaceCast::class,
                BackedEnum::class => EnumCast::class,
            ],
        ]);
        app()->forgetInstance(DataConfig::class);
        app(DataConfig::class)->enforceMorphMap([
            'field_expression' => FieldExpression::class,
            'relationship_expression' => RelationshipExpression::class,
            'aggregate_expression' => AggregateFilterExpression::class,
        ]);
        parityResetDataContainer();
        DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);
        $this->actingAs(User::factory()->create());
    });

    afterEach(fn () => parityResetDataContainer());

    it('stores the same columns and filters as the create page', function (string $model, array $columns, array $filters, string $encodedRelationship) {
        $newLabel = 'Renamed column';
        $tag = Str::uuid()->toString();

        $created = parityCreateThroughCreatePage(
            "created-{$tag}",
            $model,
            array_map(fn (array $column, int $index): array => $index === 1 ? [...$column, 'label' => $newLabel] : $column, $columns, array_keys($columns)),
            $filters,
        );

        $storedByCreatePage = parityStoredColumns($created);
        $storedByCreatePage[1]['label'] = $columns[1]['label'];

        $edited = CustomReport::factory()->createSimple([
            'name' => "edited-{$tag}",
            'creator_id' => auth()->id(),
            'data_model' => $model,
            'columns' => $storedByCreatePage,
            'filters' => parityStoredFilters($created),
        ]);

        $slideover = Livewire::test(ViewCustomReport::class, ['record' => $edited->getKey()])->mountAction('edit');
        $columnKey = array_keys($slideover->get('mountedActions.0.data.columns'))[1];

        $slideover
            ->set("mountedActions.0.data.columns.{$columnKey}.label", $newLabel)
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $editedColumns = parityStoredColumns($edited->fresh());
        $editedFilters = parityStoredFilters($edited->fresh());
        $createdFilters = parityStoredFilters($created);

        expect($editedColumns)->toBe(parityStoredColumns($created))
            ->and(collect($editedColumns)->pluck('relationship')->all())->toContain($encodedRelationship)
            ->and($editedFilters)->toHaveCount(count($filters));

        foreach ($editedFilters as $group) {
            expect($group)->toHaveKey('logic_operator', 'and');
        }

        foreach ($createdFilters as $group) {
            expect($group)->not->toHaveKey('logic_operator');
        }

        $withoutGroupLogicOperator = fn (array $groups): array => array_map(
            fn (array $group): array => parityWithoutIds(Arr::except($group, 'logic_operator')),
            $groups,
        );

        expect($withoutGroupLogicOperator($editedFilters))->toBe($withoutGroupLogicOperator($createdFilters));
    })->with('report parity shapes');

    it('stores the same columns and filters through the report builder as the create page', function (string $model, array $columns, array $filters) {
        $tag = Str::uuid()->toString();
        $created = parityCreateThroughCreatePage("created-{$tag}", $model, $columns, $filters);

        $built = app(ReportWriter::class)
            ->createDraft(auth()->user(), "built-{$tag}", app(ReportInspector::class)->definitionOf($created))
            ->report;

        $withoutNullAggregateFilters = fn (array $columns): array => array_map(
            fn (array $column): array => ($column['aggregate_filters'] ?? null) === null ? Arr::except($column, 'aggregate_filters') : $column,
            $columns,
        );

        expect($withoutNullAggregateFilters(parityStoredColumns($built)))->toBe($withoutNullAggregateFilters(parityStoredColumns($created)))
            ->and(array_map(parityWithoutIds(...), parityStoredFilters($built)))
            ->toBe(array_map(parityWithoutIds(...), parityStoredFilters($created)));
    })->with('report parity shapes');

    it('keeps Save changes working after the original is shared in the edit slideover', function (string $model, array $columns, array $filters) {
        $assistantColumns = array_map(fn (array $column): ColumnData => new ColumnData(
            field: $column['field'],
            label: $column['label'],
            type: ColumnType::from($column['type']),
            aggregateFunction: isset($column['aggregate_function']) ? AggregateFunction::from($column['aggregate_function']) : null,
            relationship: $column['relationship'],
            classification: ColumnClassification::from($column['classification']),
        ), $columns);
        $assistantFilters = $filters === [] ? [] : app(FilterTreeConverter::class)->toStorage(['filters' => parityWithoutBlanks($filters)]);
        $writer = app(ReportWriter::class);
        $draft = $writer->createDraft(auth()->user(), 'Sales', new ReportDefinition($model, $assistantColumns, $assistantFilters))->report;
        $original = $writer->publish($draft, auth()->user());
        $copy = $writer->workingCopyFor($original->fresh(), auth()->user());
        $storedBefore = parityStoredColumns($original->fresh());
        $recipient = User::factory()->create();

        Livewire::test(ViewCustomReport::class, ['record' => $original->getKey()])
            ->callAction('edit', ['users' => [$recipient->getKey()]])
            ->assertHasNoActionErrors();

        expect(parityStoredColumns($original->fresh()))->not->toBe($storedBefore)
            ->and($original->fresh()->users->modelKeys())->toBe([$recipient->getKey()])
            ->and($writer->publish($copy->fresh(), auth()->user())->getKey())->toBe($original->getKey());
    })->with('report parity shapes');

    it('keeps Save changes working after an original saved before column classifications is shared in the edit slideover', function () {
        $writer = app(ReportWriter::class);
        $definition = ReportDefinition::from(['data_model' => User::class, 'columns' => [parityColumn('name', 'Name', null)], 'filter_groups' => []]);
        $original = $writer->publish($writer->createDraft(auth()->user(), 'Sales', $definition)->report, auth()->user());
        DB::table($original->getTable())->where('id', $original->getKey())->update(['columns' => json_encode([
            ['field' => 'name', 'label' => 'Name', 'type' => 'text', 'relationship' => null, 'settings' => [], 'aggregate_function' => null],
            ['field' => 'id', 'label' => 'Posts', 'type' => 'number', 'relationship' => 'posts', 'settings' => [], 'aggregate_function' => 'count'],
        ])]);
        $copy = $writer->workingCopyFor($original->fresh(), auth()->user());

        Livewire::test(ViewCustomReport::class, ['record' => $original->getKey()])
            ->callAction('edit', ['users' => [User::factory()->create()->getKey()]])
            ->assertHasNoActionErrors();

        expect(array_column(parityStoredColumns($original->fresh()), 'classification'))->toBe(['simple', 'aggregate'])
            ->and($writer->publish($copy->fresh(), auth()->user())->getKey())->toBe($original->getKey());
    });

    it('keeps Save changes working after an original with legacy value_array conditions is shared in the edit slideover', function (array $condition) {
        $writer = app(ReportWriter::class);
        $definition = ReportDefinition::from(['data_model' => Post::class, 'columns' => [parityColumn('title', 'Title', null)], 'filter_groups' => []]);
        $original = $writer->publish($writer->createDraft(auth()->user(), 'Sales', $definition)->report, auth()->user());
        DB::table($original->getTable())->where('id', $original->getKey())->update(['filters' => json_encode([[
            'type' => 'filter_group',
            'data' => ['logic_operator' => 'and', 'expressions' => [
                ['type' => 'relationship_expression', 'data' => ['type' => 'has', 'parent_relationship' => 'user', 'child_relationship' => null, 'fields' => [
                    ['type' => 'field_expression', 'data' => ['field' => 'name', 'value_start' => null, 'value_end' => null, ...$condition]],
                ]]],
            ]],
        ]])]);
        $copy = $writer->workingCopyFor($original->fresh(), auth()->user());

        Livewire::test(ViewCustomReport::class, ['record' => $original->getKey()])
            ->callAction('edit', ['users' => [User::factory()->create()->getKey()]])
            ->assertHasNoActionErrors();

        expect($writer->publish($copy->fresh(), auth()->user())->getKey())->toBe($original->getKey());
    })->with([
        'an empty value_array beside a value' => [['operator' => 'equals', 'value' => 'Ada', 'value_array' => []]],
        'a value_array holding the values' => [['operator' => 'in', 'value' => null, 'value_array' => ['Ada', 'Grace']]],
    ]);

    it('keeps Save changes working after an original with a custom field column is shared in the edit slideover', function (?array $storedColumns) {
        config()->set('data-lens.integrations.custom_fields', true);
        $section = CustomFieldSection::firstOrCreate(['entity_type' => Contact::class, 'code' => 'profile'], ['name' => 'Profile', 'type' => 'section', 'active' => true]);
        CustomField::create(['entity_type' => Contact::class, 'custom_field_section_id' => $section->getKey(), 'code' => 'hmis_id', 'name' => 'HMIS id', 'type' => 'text', 'active' => true]);
        $writer = app(ReportWriter::class);
        $definition = ReportDefinition::from(['data_model' => Contact::class, 'columns' => [parityColumn('name', 'Name', null), parityColumn('custom_fields::hmis_id', 'HMIS id', null)], 'filter_groups' => []]);
        $original = $writer->publish($writer->createDraft(auth()->user(), 'Contacts', $definition)->report, auth()->user());

        if ($storedColumns !== null) {
            DB::table($original->getTable())->where('id', $original->getKey())->update(['columns' => json_encode($storedColumns)]);
        }

        $copy = $writer->workingCopyFor($original->fresh(), auth()->user());

        Livewire::test(ViewCustomReport::class, ['record' => $original->getKey()])
            ->callAction('edit', ['users' => [User::factory()->create()->getKey()]])
            ->assertHasNoActionErrors();

        expect($writer->publish($copy->fresh(), auth()->user())->getKey())->toBe($original->getKey());
    })->with([
        'built by the builder' => [null],
        'a legacy row' => [[
            ['field' => 'name', 'label' => 'Name', 'type' => 'text', 'relationship' => null, 'settings' => [], 'aggregate_function' => null],
            ['field' => 'custom_fields::hmis_id', 'label' => 'HMIS id', 'type' => 'text', 'relationship' => null, 'settings' => [], 'aggregate_function' => null],
        ]],
    ]);

    it('refuses Save changes when an aggregate filter of the original changed', function (string $title, string $operator) {
        $storeColumns = fn (CustomReport $report, string $title, string $operator): int => DB::table($report->getTable())->where('id', $report->getKey())->update(['columns' => json_encode([
            parityColumn('name', 'Name', null),
            parityColumn('id', 'Posts', 'posts', 'aggregate', ['type' => 'number', 'aggregate_function' => 'count', 'settings' => [
                'classification' => 'aggregate',
                'aggregate_filters' => parityFilters('title', $title),
                'aggregate_filters_logic_operator' => $operator,
            ]]),
        ])]);
        $writer = app(ReportWriter::class);
        $definition = ReportDefinition::from(['data_model' => User::class, 'columns' => [parityColumn('name', 'Name', null)], 'filter_groups' => []]);
        $original = $writer->publish($writer->createDraft(auth()->user(), 'Sales', $definition)->report, auth()->user());
        $storeColumns($original, 'A', 'and');
        $copy = $writer->workingCopyFor($original->fresh(), auth()->user());
        $storeColumns($original, $title, $operator);

        expect(fn () => $writer->publish($copy->fresh(), auth()->user()))->toThrow(OriginalChangedSinceCopy::class);
    })->with([
        'filter value' => ['B', 'and'],
        'operator between the filter groups' => ['A', 'or'],
    ]);

    it('stores the same columns and filters from the raw shape the assistant builds as the create page', function (string $model, array $columns, array $filters) {
        $tag = Str::uuid()->toString();
        $created = parityCreateThroughCreatePage("created-{$tag}", $model, $columns, $filters);

        $assistantColumns = array_map(fn (array $column): ColumnData => new ColumnData(
            field: $column['field'],
            label: $column['label'],
            type: ColumnType::from($column['type']),
            aggregateFunction: isset($column['aggregate_function']) ? AggregateFunction::from($column['aggregate_function']) : null,
            relationship: $column['relationship'],
            classification: ColumnClassification::from($column['classification']),
        ), $columns);

        $assistantFilters = $filters === [] ? [] : app(FilterTreeConverter::class)->toStorage(['filters' => parityWithoutBlanks($filters)]);

        $built = app(ReportWriter::class)
            ->createDraft(auth()->user(), "built-{$tag}", new ReportDefinition($model, $assistantColumns, $assistantFilters))
            ->report;

        $withoutFormOnlyKeys = fn (array $columns): array => array_map(
            fn (array $column): array => Arr::except(
                $column,
                array_filter(['settings', 'format', 'aggregate_filters'], fn (string $key): bool => in_array($column[$key] ?? null, [null, []], true) || $key === 'settings'),
            ),
            $columns,
        );

        $model::factory()->count(3)->create();
        $rowsOf = fn (CustomReport $report): array => app(ReportDataService::class)->getRawData($report)->map(fn (mixed $row): array => (array) $row)->all();

        expect($withoutFormOnlyKeys(parityStoredColumns($built)))->toBe($withoutFormOnlyKeys(parityStoredColumns($created)))
            ->and(array_map(parityWithoutIds(...), parityStoredFilters($built)))
            ->toBe(array_map(parityWithoutIds(...), parityStoredFilters($created)))
            ->and($rowsOf($built->fresh()))->toBe($rowsOf($created->fresh()));
    })->with('report parity shapes');
});

describe('report data model choices', function () {
    beforeEach(function () {
        app()->setBasePath(dirname(__DIR__, 2));
        Filament::setCurrentPanel(Filament::getPanel('test'));
        DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models', dirname(__DIR__, 2) . '/src/Models']);
        $this->actingAs(User::factory()->create());
    });

    it('lists ordinary models but not the report models', function () {
        Livewire::test(CreateCustomReport::class)
            ->assertFormFieldExists('data_model', fn ($field): bool => array_key_exists(Post::class, $field->getOptions())
                && ! array_key_exists(HostCustomReport::class, $field->getOptions())
                && ! array_key_exists(CustomReport::class, $field->getOptions()));
    });

    it('refuses a submitted report model and saves nothing', function () {
        Livewire::test(CreateCustomReport::class)
            ->fillForm(['name' => 'Everyone\'s reports', 'data_model' => HostCustomReport::class])
            ->call('create')
            ->assertHasFormErrors(['data_model']);

        expect(CustomReport::query()->count())->toBe(0);
    });
});
