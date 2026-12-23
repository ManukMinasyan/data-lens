<?php

use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumn;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateFilterApplier;
use Padmission\DataLens\Columns\Table\Aggregate\CustomFieldProcessor;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\ColumnSettingsData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Exceptions\AggregateColumnException;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\AggregateQueryModifier;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

uses(RefreshDatabase::class);

class SelfReferencingContact extends Model
{
    protected $table = 'contacts';

    protected $guarded = ['id'];

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}

beforeEach(function () {
    $this->user = User::factory()->create();
});

describe('AggregateColumn - Basic Creation', function () {
    it('can create a COUNT aggregate column', function () {
        $columnData = new ColumnData(
            field: 'id',
            label: 'Comments Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'comments'
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make($this->user, $columnData);

        expect($column)->toBeInstanceOf(TextColumn::class)
            ->and($column->getLabel())->toBe('Comments Count')
            ->and($column->getName())->toBe('comments_count');
    });

    it('can create a SUM aggregate column', function () {
        $columnData = new ColumnData(
            field: 'amount',
            label: 'Total Amount',
            type: ColumnType::MONEY,
            aggregateFunction: AggregateFunction::SUM,
            relationship: 'orders'
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make($this->user, $columnData);

        expect($column)->toBeInstanceOf(TextColumn::class)
            ->and($column->getLabel())->toBe('Total Amount')
            ->and($column->getName())->toBe('orders_sum_amount');
    });

    it('can create an AVG aggregate column', function () {
        $columnData = new ColumnData(
            field: 'score',
            label: 'Average Score',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::AVG,
            relationship: 'ratings'
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make($this->user, $columnData);

        expect($column)->toBeInstanceOf(TextColumn::class)
            ->and($column->getLabel())->toBe('Average Score')
            ->and($column->getName())->toBe('ratings_avg_score');
    });
});

describe('AggregateColumn - Validation', function () {
    it('throws exception when missing relationship', function () {
        $columnData = new ColumnData(
            field: 'amount',
            label: 'Total Amount',
            type: ColumnType::MONEY,
            aggregateFunction: AggregateFunction::SUM,
            relationship: null
        );

        $aggregateColumn = app(AggregateColumn::class);

        expect(fn () => $aggregateColumn->make($this->user, $columnData))
            ->toThrow(AggregateColumnException::class, "Cannot create aggregate column for 'amount' without a relationship");
    });

    it('throws exception when missing aggregate function', function () {
        $columnData = new ColumnData(
            field: 'amount',
            label: 'Total Amount',
            type: ColumnType::MONEY,
            aggregateFunction: null,
            relationship: 'orders'
        );

        $aggregateColumn = app(AggregateColumn::class);

        expect(fn () => $aggregateColumn->make($this->user, $columnData))
            ->toThrow(AggregateColumnException::class, "Cannot create aggregate column for 'amount' without an aggregate function");
    });
});

describe('AggregateColumn - Null Value Handling', function () {
    it('handles null values in COUNT aggregations', function () {
        $columnData = new ColumnData(
            field: 'id',
            label: 'Empty Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'nonexistent'
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make($this->user, $columnData);

        // Test column configuration
        expect($column->isSearchable())->toBeFalse();
        expect($column->getLabel())->toBe('Empty Count');
    });

    it('handles null values in SUM aggregations', function () {
        $columnData = new ColumnData(
            field: 'amount',
            label: 'Total Amount',
            type: ColumnType::MONEY,
            aggregateFunction: AggregateFunction::SUM,
            relationship: 'orders'
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make($this->user, $columnData);

        // Verify column is properly configured for money type
        expect($column->getLabel())->toBe('Total Amount')
            ->and($column->getName())->toBe('orders_sum_amount');
    });
});

describe('AggregateColumn - Filter Application', function () {
    it('can create aggregate column with filters', function () {
        $settings = new ColumnSettingsData(
            aggregateFilters: [
                [
                    'logic_operator' => 'and',
                    'expressions' => [
                        [
                            'type' => 'field_expression',
                            'data' => [
                                'field' => 'status',
                                'operator' => 'equals',
                                'value' => 'active',
                            ],
                        ],
                    ],
                ],
            ]
        );

        $columnData = new ColumnData(
            field: 'id',
            label: 'Active Comments Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'comments',
            settings: $settings
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make($this->user, $columnData);

        expect($column)->toBeInstanceOf(TextColumn::class)
            ->and($column->getLabel())->toBe('Active Comments Count');
    });
});

describe('AggregateColumn - Column Name Generation', function () {
    it('generates correct column names for different aggregate functions', function () {
        $testCases = [
            [AggregateFunction::COUNT, 'posts_count'],
            [AggregateFunction::COUNT_DISTINCT, 'posts_distinct_count_category'],
            [AggregateFunction::SUM, 'posts_sum_views'],
            [AggregateFunction::AVG, 'posts_avg_views'],
            [AggregateFunction::MIN, 'posts_min_views'],
            [AggregateFunction::MAX, 'posts_max_views'],
        ];

        foreach ($testCases as [$function, $expectedName]) {
            $columnData = new ColumnData(
                field: 'category',
                label: 'Test Column',
                type: ColumnType::NUMBER,
                aggregateFunction: $function,
                relationship: 'posts'
            );

            if ($function === AggregateFunction::COUNT_DISTINCT) {
                $columnData = new ColumnData(
                    field: 'category',
                    label: 'Test Column',
                    type: ColumnType::NUMBER,
                    aggregateFunction: $function,
                    relationship: 'posts'
                );
            } else {
                $columnData = new ColumnData(
                    field: 'views',
                    label: 'Test Column',
                    type: ColumnType::NUMBER,
                    aggregateFunction: $function,
                    relationship: 'posts'
                );
            }

            $aggregateColumn = app(AggregateColumn::class);
            $column = $aggregateColumn->make($this->user, $columnData);

            expect($column->getName())->toBe($expectedName);
        }
    });
});

describe('AggregateColumn - State over a relationship that joins a second table', function () {
    beforeEach(function () {
        $this->country = Country::create(['name' => 'Abode', 'code' => 'AB']);
        $resident = User::factory()->create(['country_id' => $this->country->id]);
        $this->posts = collect(['One', 'Two'])->map(
            fn (string $title): Post => Post::create(['title' => $title, 'content' => $title, 'user_id' => $resident->id])
        );
    });

    function aggregateStateFor(Country $country, AggregateFunction $function): mixed
    {
        $column = app(AggregateColumn::class)->make($country, new ColumnData(
            field: 'id',
            label: 'Posts',
            type: ColumnType::NUMBER,
            aggregateFunction: $function,
            relationship: 'posts'
        ));

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mountedColumn = $table->getColumns()[$column->getName()];
        $mountedColumn->record($country);

        return $mountedColumn->getState();
    }

    it('counts distinct values of a column the intermediate table also has', function () {
        expect((int) aggregateStateFor($this->country, AggregateFunction::COUNT_DISTINCT))->toBe(2);
    });

    it('looks the column up once per column, not once per row', function () {
        config()->set('data-lens.cache.enabled', false);
        $countries = collect([$this->country, Country::create(['name' => 'Bay', 'code' => 'BY']), Country::create(['name' => 'Cove', 'code' => 'CV'])]);

        $column = app(AggregateColumn::class)->make($this->country, new ColumnData(
            field: 'id',
            label: 'Posts',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT_DISTINCT,
            relationship: 'posts'
        ));
        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mountedColumn = $table->getColumns()[$column->getName()];

        $schemaQueries = 0;
        DB::listen(function ($query) use (&$schemaQueries): void {
            if (str_contains($query->sql, 'information_schema')) {
                $schemaQueries++;
            }
        });

        $countries->each(fn (Country $country) => $mountedColumn->record($country)->getState());

        expect($schemaQueries)->toBe(1);
    });

    it('concatenates values of a column the intermediate table also has', function () {
        $state = aggregateStateFor($this->country, AggregateFunction::CONCATENATE);

        expect($state)->toContain((string) $this->posts[0]->id)
            ->and($state)->toContain((string) $this->posts[1]->id);
    });
});

describe('AggregateColumn - Filters on a column a joined table also has', function () {
    beforeEach(function () {
        $this->country = Country::create(['name' => 'Abode', 'code' => 'AB']);
        $this->resident = User::factory()->create(['country_id' => $this->country->id]);
        $this->posts = collect(['One', 'Two'])->map(
            fn (string $title): Post => Post::create(['title' => $title, 'content' => $title, 'user_id' => $this->resident->id])
        );
        $this->filteredPostId = $this->posts[1]->id;
    });

    function filterOn(string $field, mixed $value, string $operator = 'equals'): ColumnSettingsData
    {
        return new ColumnSettingsData(aggregateFilters: [[
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [[
                    'type' => 'field_expression',
                    'data' => ['field' => $field, 'operator' => $operator, 'value' => $value],
                ]],
            ],
        ]]);
    }

    function filteredAggregateColumn(Model $record, AggregateFunction $function, string $relationship, ColumnSettingsData $settings, string $field = 'id'): TextColumn
    {
        $column = app(AggregateColumn::class)->make($record, new ColumnData(
            field: $field,
            label: 'Related',
            type: ColumnType::NUMBER,
            aggregateFunction: $function,
            relationship: $relationship,
            settings: $settings,
        ));

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);

        return $table->getColumns()[$column->getName()];
    }

    function filteredReportRow(string $model, int $recordId, AggregateFunction $function, string $relationship, ColumnSettingsData $settings): Model
    {
        $report = new CustomReport([
            'data_model' => $model,
            'columns' => [[
                'field' => 'id',
                'label' => 'Related',
                'type' => ColumnType::NUMBER->value,
                'aggregate_function' => $function->value,
                'relationship' => $relationship,
                'classification' => ColumnClassification::AGGREGATE->value,
                'settings' => ['aggregateFilters' => $settings->aggregateFilters],
            ]],
        ]);

        return (new AggregateQueryModifier)->apply($model::query(), $report)->get()->firstWhere('id', $recordId);
    }

    it('counts only the matching related row in the column state', function () {
        $column = filteredAggregateColumn($this->country, AggregateFunction::COUNT_DISTINCT, 'posts', filterOn('id', $this->filteredPostId));

        expect((int) $column->record($this->country)->getState())->toBe(1);
    });

    it('concatenates only the matching related row in the column state', function () {
        $column = filteredAggregateColumn($this->country, AggregateFunction::CONCATENATE, 'posts', filterOn('id', $this->filteredPostId));

        expect($column->record($this->country)->getState())->toBe((string) $this->filteredPostId);
    });

    it('aggregates only the matching related row in the report query', function (AggregateFunction $function) {
        $row = filteredReportRow(Country::class, $this->country->id, $function, 'posts', filterOn('id', $this->filteredPostId));
        $alias = $function === AggregateFunction::COUNT ? 'posts_count' : "posts_{$function->value}_id";

        expect((int) $row->{$alias})->toBe($function === AggregateFunction::COUNT ? 1 : $this->filteredPostId);
    })->with([AggregateFunction::COUNT, AggregateFunction::SUM, AggregateFunction::AVG, AggregateFunction::MIN, AggregateFunction::MAX]);

    it('aggregates only the matching related row in the sort query', function (AggregateFunction $function, string $alias) {
        $column = filteredAggregateColumn($this->country, $function, 'posts', filterOn('id', $this->filteredPostId));
        $row = $column->applyRelationshipAggregates(Country::query())->whereKey($this->country->id)->first();

        expect((int) $row->{$alias})->toBe($function === AggregateFunction::COUNT ? 1 : $this->filteredPostId);
    })->with([
        [AggregateFunction::COUNT, 'posts_count'],
        [AggregateFunction::SUM, 'posts_sum_id'],
    ]);

    it('keeps a filter on a plain has-many relation reading the related row', function () {
        $row = filteredReportRow(User::class, $this->resident->id, AggregateFunction::SUM, 'posts', filterOn('id', $this->filteredPostId));

        expect((int) $row->posts_sum_id)->toBe($this->filteredPostId);
    });

    it('reads the filtered row from the inner table of a self-referencing relation', function () {
        $parent = SelfReferencingContact::create(['name' => 'Parent']);
        $children = collect(['First', 'Second'])->map(fn (string $name) => SelfReferencingContact::create(['name' => $name, 'parent_id' => $parent->id]));

        $row = filteredReportRow(SelfReferencingContact::class, $parent->id, AggregateFunction::COUNT, 'children', filterOn('id', $children[1]->id));

        expect($row->children_count)->toBe(1);
    });

    it('looks each column up once, not once per row', function () {
        config()->set('data-lens.cache.enabled', false);
        $countries = collect([$this->country, Country::create(['name' => 'Bay', 'code' => 'BY']), Country::create(['name' => 'Cove', 'code' => 'CV'])]);
        $column = filteredAggregateColumn($this->country, AggregateFunction::COUNT_DISTINCT, 'posts', filterOn('title', 'Two'));

        $schemaQueries = 0;
        DB::listen(function ($query) use (&$schemaQueries): void {
            if (str_contains($query->sql, 'information_schema')) {
                $schemaQueries++;
            }
        });

        $countries->each(fn (Country $country) => $column->record($country)->getState());

        expect($schemaQueries)->toBe(2);
    });

    it('skips the column lookup for a field that cannot be a bare column', function (string $field) {
        config()->set('data-lens.cache.enabled', false);
        $columnData = new ColumnData(field: 'id', label: 'Related', type: ColumnType::NUMBER, aggregateFunction: AggregateFunction::COUNT, settings: filterOn($field, 'Two'));

        $schemaQueries = 0;
        DB::listen(function ($query) use (&$schemaQueries): void {
            if (str_contains($query->sql, 'information_schema')) {
                $schemaQueries++;
            }
        });

        $sql = (new AggregateFilterApplier)->applyFilters(DB::table('posts as subq_related'), $columnData)->toSql();

        expect($schemaQueries)->toBe(0)
            ->and($sql)->toContain(DB::connection()->getQueryGrammar()->wrap($field));
    })->with(['subq_related.title', 'content->en']);

    it('counts the rows matching either filter group under the OR operator', function () {
        $thirdPost = Post::create(['title' => 'Three', 'content' => 'Three', 'user_id' => $this->resident->id]);
        $settings = new ColumnSettingsData(
            aggregateFiltersLogicOperator: LogicOperator::OR,
            aggregateFilters: [...filterOn('id', $this->posts[0]->id)->aggregateFilters, ...filterOn('id', $thirdPost->id)->aggregateFilters],
        );

        $stateColumn = filteredAggregateColumn($this->country, AggregateFunction::COUNT_DISTINCT, 'posts', $settings);
        $sortRow = filteredAggregateColumn($this->country, AggregateFunction::COUNT, 'posts', $settings)
            ->applyRelationshipAggregates(Country::query())->whereKey($this->country->id)->first();

        expect((int) $stateColumn->record($this->country)->getState())->toBe(2)
            ->and((int) $sortRow->posts_count)->toBe(2);
    });

    it('sums and sorts a custom field over only the filtered related rows', function () {
        Cache::flush();
        CacheManager::clear();
        CustomFieldProcessor::clearCache();
        config()->set('data-lens.integrations.custom_fields', true);

        $section = CustomFieldSection::create(['entity_type' => Contact::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true]);
        $score = CustomField::create(['entity_type' => Contact::class, 'custom_field_section_id' => $section->getKey(), 'code' => 'score', 'name' => 'Score', 'type' => 'number', 'active' => true]);
        $mostlyExcluded = $this->resident;
        $fullyIncluded = User::factory()->create();
        $excluded = Contact::create(['name' => 'Excluded', 'user_id' => $mostlyExcluded->id]);
        Contact::create(['name' => 'Kept', 'user_id' => $mostlyExcluded->id])->customFieldValues()->create(['custom_field_id' => $score->getKey(), 'integer_value' => 1]);
        Contact::create(['name' => 'Kept', 'user_id' => $fullyIncluded->id])->customFieldValues()->create(['custom_field_id' => $score->getKey(), 'integer_value' => 50]);
        $excluded->customFieldValues()->create(['custom_field_id' => $score->getKey(), 'integer_value' => 100]);

        // Unfiltered, the first user leads 101 to 50; only the filter on contacts.id reverses the order.
        $column = filteredAggregateColumn($mostlyExcluded, AggregateFunction::SUM, 'contacts', filterOn('id', $excluded->id, 'not_equals'), field: 'custom_fields::score');
        $sorted = User::query()->select('users.*')->whereKey([$mostlyExcluded->id, $fullyIncluded->id]);
        $column->applySort($sorted, 'desc');

        expect((int) $column->record($mostlyExcluded)->getState())->toBe(1)
            ->and((int) $column->record($fullyIncluded)->getState())->toBe(50)
            ->and($sorted->pluck('id')->all())->toBe([$fullyIncluded->id, $mostlyExcluded->id]);
    });

    it('uses a filtered aggregate over a relation that joins a second table as a calculated operand', function () {
        $report = CustomReport::factory()->createSimple([
            'data_model' => Country::class,
            'columns' => [
                ['field' => 'name', 'type' => ColumnType::TEXT->value, 'label' => 'Name', 'relationship' => null, 'settings' => [], 'aggregate_function' => null, 'classification' => ColumnClassification::SIMPLE->value],
                ['field' => 'id', 'type' => ColumnType::NUMBER->value, 'label' => 'Posts', 'relationship' => 'posts', 'settings' => ['aggregateFilters' => filterOn('id', $this->filteredPostId)->aggregateFilters], 'aggregate_function' => AggregateFunction::SUM->value, 'classification' => ColumnClassification::AGGREGATE->value],
                ['field' => 'Double', 'type' => ColumnType::NUMBER->value, 'label' => 'Double', 'relationship' => null, 'settings' => [], 'aggregate_function' => null, 'classification' => ColumnClassification::CALCULATED->value, 'calculated_expression' => ['leftOperand' => 'posts_sum_id', 'leftOperandType' => 'column', 'operation' => '*', 'rightOperand' => '2', 'rightOperandType' => 'constant']],
            ],
        ]);
        $query = Country::query();

        (new CalculatedFieldQueryModifier)->apply($query, $report);

        expect((int) $query->whereKey($this->country->id)->first()->calculated_double)->toBe($this->filteredPostId * 2);
    });

    it('keeps a calculated operand over a filtered plain has-many relation', function () {
        $report = CustomReport::factory()->createSimple([
            'data_model' => User::class,
            'columns' => [
                ['field' => 'name', 'type' => ColumnType::TEXT->value, 'label' => 'Name', 'relationship' => null, 'settings' => [], 'aggregate_function' => null, 'classification' => ColumnClassification::SIMPLE->value],
                ['field' => 'id', 'type' => ColumnType::NUMBER->value, 'label' => 'Posts', 'relationship' => 'posts', 'settings' => ['aggregateFilters' => filterOn('id', $this->filteredPostId)->aggregateFilters], 'aggregate_function' => AggregateFunction::SUM->value, 'classification' => ColumnClassification::AGGREGATE->value],
                ['field' => 'Double', 'type' => ColumnType::NUMBER->value, 'label' => 'Double', 'relationship' => null, 'settings' => [], 'aggregate_function' => null, 'classification' => ColumnClassification::CALCULATED->value, 'calculated_expression' => ['leftOperand' => 'posts_sum_id', 'leftOperandType' => 'column', 'operation' => '*', 'rightOperand' => '2', 'rightOperandType' => 'constant']],
            ],
        ]);
        $query = User::query();

        (new CalculatedFieldQueryModifier)->apply($query, $report);

        expect((int) $query->whereKey($this->resident->id)->first()->calculated_double)->toBe($this->filteredPostId * 2);
    });
});

describe('AggregateColumn - Performance with Moderate Datasets', function () {
    it('handles moderate datasets efficiently', function () {
        // Create test data
        $users = User::factory()->count(50)->create();

        $columnData = new ColumnData(
            field: 'id',
            label: 'Comments Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'comments'
        );

        $aggregateColumn = app(AggregateColumn::class);

        $startTime = microtime(true);
        $column = $aggregateColumn->make($this->user, $columnData);
        $endTime = microtime(true);

        // Should create column quickly (under 1 second)
        expect($endTime - $startTime)->toBeLessThan(1.0)
            ->and($column)->toBeInstanceOf(TextColumn::class);
    });
});
