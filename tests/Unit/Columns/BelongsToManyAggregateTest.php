<?php

use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumn;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateFilterApplier;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\ColumnSettingsData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\AggregateQueryModifier;

uses(RefreshDatabase::class);

// Test models for BelongsToMany testing
class BtmTestUser extends Model
{
    protected $table = 'test_users';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function roles()
    {
        return $this->belongsToMany(BtmTestRole::class, 'test_user_roles', 'user_id', 'role_id')
            ->withPivot('assigned_at', 'priority');
    }

    public function projects()
    {
        return $this->belongsToMany(BtmTestProject::class, 'test_project_users', 'user_id', 'project_id')
            ->withPivot('hours_worked', 'is_lead');
    }

    public function projectAssignments()
    {
        return $this->belongsToMany(BtmTestProject::class, 'test_project_users', 'user_id', 'project_id')
            ->withPivot('id', 'hours_worked');
    }

    public function posts()
    {
        return $this->hasMany(BtmTestPost::class, 'user_id');
    }

    public function aliasedPosts()
    {
        return $this->hasMany(BtmTestPost::class, 'aliased_posts.user_id')->from('test_posts as aliased_posts');
    }

    public function aliasedPostsWithAuthors()
    {
        return $this->aliasedPosts()->join('test_users as authors', 'authors.id', '=', 'aliased_posts.user_id');
    }
}

class BtmTestRole extends Model
{
    protected $table = 'test_roles';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function users()
    {
        return $this->belongsToMany(BtmTestUser::class, 'test_user_roles', 'role_id', 'user_id');
    }
}

class BtmTestProject extends Model
{
    protected $table = 'test_projects';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function users()
    {
        return $this->belongsToMany(BtmTestUser::class, 'test_project_users', 'project_id', 'user_id')
            ->withPivot('hours_worked', 'is_lead');
    }
}

class BtmTestPost extends Model
{
    protected $table = 'test_posts';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function user()
    {
        return $this->belongsTo(BtmTestUser::class);
    }
}

beforeEach(function () {
    // Create test tables
    Schema::create('test_users', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('email');
    });

    Schema::create('test_roles', function ($table) {
        $table->id();
        $table->string('name');
        $table->integer('level');
    });

    Schema::create('test_projects', function ($table) {
        $table->id();
        $table->string('name');
        $table->decimal('budget', 10, 2);
    });

    Schema::create('test_user_roles', function ($table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('role_id');
        $table->timestamp('assigned_at')->nullable();
        $table->integer('priority')->default(1);
    });

    Schema::create('test_project_users', function ($table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('project_id');
        $table->decimal('hours_worked', 8, 2)->default(0);
        $table->boolean('is_lead')->default(false);
    });

    // Create test data
    $this->users = BtmTestUser::insert([
        ['name' => 'John Doe', 'email' => 'john@example.com'],
        ['name' => 'Jane Smith', 'email' => 'jane@example.com'],
        ['name' => 'Bob Johnson', 'email' => 'bob@example.com'],
    ]);

    $this->roles = BtmTestRole::insert([
        ['name' => 'Admin', 'level' => 10],
        ['name' => 'Manager', 'level' => 7],
        ['name' => 'Developer', 'level' => 5],
        ['name' => 'Intern', 'level' => 1],
    ]);

    $this->projects = BtmTestProject::insert([
        ['name' => 'Project Alpha', 'budget' => 100000],
        ['name' => 'Project Beta', 'budget' => 75000],
        ['name' => 'Project Gamma', 'budget' => 50000],
    ]);

    // Assign roles to users
    $user1 = BtmTestUser::find(1);
    $user1->roles()->attach(1, ['priority' => 10, 'assigned_at' => now()]); // Admin
    $user1->roles()->attach(3, ['priority' => 5, 'assigned_at' => now()]); // Developer

    $user2 = BtmTestUser::find(2);
    $user2->roles()->attach(2, ['priority' => 7, 'assigned_at' => now()]); // Manager
    $user2->roles()->attach(3, ['priority' => 5, 'assigned_at' => now()]); // Developer

    $user3 = BtmTestUser::find(3);
    $user3->roles()->attach(4, ['priority' => 1, 'assigned_at' => now()]); // Intern

    // Assign users to projects
    $user1->projects()->attach(1, ['hours_worked' => 120.5, 'is_lead' => true]);
    $user1->projects()->attach(2, ['hours_worked' => 80.25, 'is_lead' => false]);

    $user2->projects()->attach(1, ['hours_worked' => 95.75, 'is_lead' => false]);
    $user2->projects()->attach(3, ['hours_worked' => 150.0, 'is_lead' => true]);

    $user3->projects()->attach(2, ['hours_worked' => 40.0, 'is_lead' => false]);
    $user3->projects()->attach(3, ['hours_worked' => 20.5, 'is_lead' => false]);
});

afterEach(function () {
    Schema::dropIfExists('test_posts');
    Schema::dropIfExists('test_project_users');
    Schema::dropIfExists('test_user_roles');
    Schema::dropIfExists('test_projects');
    Schema::dropIfExists('test_roles');
    Schema::dropIfExists('test_users');
});

describe('BelongsToMany Aggregate Column Creation', function () {
    it('can create a COUNT aggregate column for BelongsToMany', function () {
        $columnData = new ColumnData(
            field: 'id',
            label: 'Roles Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'roles'
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make(new BtmTestUser, $columnData);

        expect($column)->toBeInstanceOf(TextColumn::class)
            ->and($column->getLabel())->toBe('Roles Count')
            ->and($column->getName())->toBe('roles_count');
    });

    it('can create a SUM aggregate column for BelongsToMany pivot data', function () {
        $columnData = new ColumnData(
            field: 'hours_worked',
            label: 'Total Hours',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::SUM,
            relationship: 'projects'
        );

        $aggregateColumn = app(AggregateColumn::class);
        $column = $aggregateColumn->make(new BtmTestUser, $columnData);

        expect($column)->toBeInstanceOf(TextColumn::class)
            ->and($column->getLabel())->toBe('Total Hours')
            ->and($column->getName())->toBe('projects_sum_hours_worked');
    });

    it('can create AVG, MIN, MAX aggregate columns for BelongsToMany', function () {
        $functions = [
            [AggregateFunction::AVG, 'projects_avg_budget'],
            [AggregateFunction::MIN, 'projects_min_budget'],
            [AggregateFunction::MAX, 'projects_max_budget'],
        ];

        foreach ($functions as [$function, $expectedName]) {
            $columnData = new ColumnData(
                field: 'budget',
                label: ucfirst($function->value) . ' Budget',
                type: ColumnType::MONEY,
                aggregateFunction: $function,
                relationship: 'projects'
            );

            $aggregateColumn = app(AggregateColumn::class);
            $column = $aggregateColumn->make(new BtmTestUser, $columnData);

            expect($column->getName())->toBe($expectedName);
        }
    });
});

describe('BelongsToMany Query Modification', function () {
    it('applies withCount for BelongsToMany relationships', function () {
        $report = new CustomReport([
            'data_model' => BtmTestUser::class,
            'columns' => [
                [
                    'field' => 'id',
                    'label' => 'Roles Count',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::COUNT->value,
                    'relationship' => 'roles',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
            ],
        ]);

        $modifier = new AggregateQueryModifier;
        $query = BtmTestUser::query();
        $modifiedQuery = $modifier->apply($query, $report);

        $results = $modifiedQuery->get();

        expect($results->first()->roles_count)->toBe(2) // User 1 has 2 roles
            ->and($results->get(1)->roles_count)->toBe(2) // User 2 has 2 roles
            ->and($results->get(2)->roles_count)->toBe(1); // User 3 has 1 role
    });

    it('applies withSum for BelongsToMany relationships', function () {
        $report = new CustomReport([
            'data_model' => BtmTestUser::class,
            'columns' => [
                [
                    'field' => 'budget',
                    'label' => 'Total Budget',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::SUM->value,
                    'relationship' => 'projects',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
            ],
        ]);

        $modifier = new AggregateQueryModifier;
        $query = BtmTestUser::query();
        $modifiedQuery = $modifier->apply($query, $report);

        $results = $modifiedQuery->get();

        expect((float) $results->first()->projects_sum_budget)->toBe(175000.0) // 100000 + 75000
            ->and((float) $results->get(1)->projects_sum_budget)->toBe(150000.0) // 100000 + 50000
            ->and((float) $results->get(2)->projects_sum_budget)->toBe(125000.0); // 75000 + 50000
    });

    it('applies multiple aggregate functions simultaneously', function () {
        $report = new CustomReport([
            'data_model' => BtmTestUser::class,
            'columns' => [
                [
                    'field' => 'id',
                    'label' => 'Roles Count',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::COUNT->value,
                    'relationship' => 'roles',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'level',
                    'label' => 'Max Role Level',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::MAX->value,
                    'relationship' => 'roles',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'budget',
                    'label' => 'Total Budget',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::SUM->value,
                    'relationship' => 'projects',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
            ],
        ]);

        $modifier = new AggregateQueryModifier;
        $query = BtmTestUser::query();
        $modifiedQuery = $modifier->apply($query, $report);

        $results = $modifiedQuery->get();
        $user1 = $results->first();

        expect($user1->roles_count)->toBe(2)
            ->and((int) $user1->roles_max_level)->toBe(10) // Admin level is 10
            ->and((float) $user1->projects_sum_budget)->toBe(175000.0);
    });
});

describe('BelongsToMany Pivot Field Aggregation', function () {
    it('properly aggregates pivot table fields', function () {
        $report = new CustomReport([
            'data_model' => BtmTestUser::class,
            'columns' => [
                [
                    'field' => 'pivot.hours_worked',
                    'label' => 'Total Hours Worked',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::SUM->value,
                    'relationship' => 'projects',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'pivot.priority',
                    'label' => 'Max Priority',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::MAX->value,
                    'relationship' => 'roles',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
            ],
        ]);

        $modifier = new AggregateQueryModifier;
        $query = BtmTestUser::query();
        $modifiedQuery = $modifier->apply($query, $report);

        // Enable query log to debug
        DB::enableQueryLog();

        $results = $modifiedQuery->get();

        // Get the queries that were run
        $queries = DB::getQueryLog();

        $user1 = $results->first();
        $user2 = $results->get(1);

        expect((float) $user1->projects_sum_pivothours_worked)->toBe(200.75)
            ->and((int) $user1->roles_max_pivotpriority)->toBe(10)
            ->and((float) $user2->projects_sum_pivothours_worked)->toBe(245.75)
            ->and((int) $user2->roles_max_pivotpriority)->toBe(7);
    });
});

describe('BelongsToMany with HasMany mixed relationships', function () {
    it('handles reports with both HasMany and BelongsToMany aggregates', function () {
        // Add a HasMany relationship to TestUser
        Schema::create('test_posts', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('title');
            $table->integer('views')->default(0);
        });

        // Create some posts
        BtmTestPost::insert([
            ['user_id' => 1, 'title' => 'Post 1', 'views' => 100],
            ['user_id' => 1, 'title' => 'Post 2', 'views' => 150],
            ['user_id' => 2, 'title' => 'Post 3', 'views' => 200],
        ]);

        $report = new CustomReport([
            'data_model' => BtmTestUser::class,
            'columns' => [
                [
                    'field' => 'id',
                    'label' => 'Posts Count',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::COUNT->value,
                    'relationship' => 'posts',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'views',
                    'label' => 'Total Views',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::SUM->value,
                    'relationship' => 'posts',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
                [
                    'field' => 'id',
                    'label' => 'Roles Count',
                    'type' => ColumnType::NUMBER->value,
                    'aggregate_function' => AggregateFunction::COUNT->value,
                    'relationship' => 'roles',
                    'classification' => ColumnClassification::AGGREGATE->value,
                ],
            ],
        ]);

        $modifier = new AggregateQueryModifier;
        $query = BtmTestUser::query();
        $modifiedQuery = $modifier->apply($query, $report);

        $results = $modifiedQuery->get();
        $user1 = $results->first();

        expect($user1->posts_count)->toBe(2)
            ->and((int) $user1->posts_sum_views)->toBe(250) // 100 + 150
            ->and($user1->roles_count)->toBe(2);

        Schema::dropIfExists('test_posts');
    });
});

describe('BelongsToMany Pivot Field State', function () {
    function pivotStateFor(string $field, AggregateFunction $function, string $relationship = 'projects', int $userId = 1): mixed
    {
        $column = app(AggregateColumn::class)->make(new BtmTestUser, new ColumnData(
            field: $field,
            label: 'Hours Worked',
            type: ColumnType::NUMBER,
            aggregateFunction: $function,
            relationship: $relationship
        ));

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mountedColumn = $table->getColumns()[$column->getName()];
        $mountedColumn->record(BtmTestUser::find($userId));

        return $mountedColumn->getState();
    }

    it('reads a pivot column named with or without its prefix', function (string $field) {
        expect((int) pivotStateFor($field, AggregateFunction::COUNT_DISTINCT))->toBe(2)
            ->and(pivotStateFor($field, AggregateFunction::CONCATENATE))->toBe('120.50, 80.25');
    })->with(['hours_worked', 'pivot.hours_worked']);

    it('reads the related column when the pivot declares a column of the same name', function () {
        expect(pivotStateFor('id', AggregateFunction::CONCATENATE, 'projectAssignments', userId: 2))->toBe('1, 3');
    });

    it('leaves a column only the pivot carries to the database when the relation does not declare it', function () {
        expect((int) pivotStateFor('is_lead', AggregateFunction::COUNT_DISTINCT, 'projectAssignments'))->toBe(2);
    });

    function createTestPosts(): void
    {
        Schema::create('test_posts', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('title');
        });
        BtmTestPost::insert([
            ['user_id' => 1, 'title' => 'Same'],
            ['user_id' => 1, 'title' => 'Same'],
            ['user_id' => 1, 'title' => 'Other'],
        ]);
    }

    it('counts a column only the aliased table carries', function (string $relationship) {
        createTestPosts();

        expect((int) pivotStateFor('title', AggregateFunction::COUNT_DISTINCT, $relationship))->toBe(2);
    })->with(['aliasedPosts', 'aliasedPostsWithAuthors']);

    it('reads a column the aliased table shares with a joined table from the aliased table', function (string $relationship) {
        createTestPosts();

        expect((int) pivotStateFor('id', AggregateFunction::COUNT_DISTINCT, $relationship))->toBe(3)
            ->and(pivotStateFor('id', AggregateFunction::CONCATENATE, $relationship))->toBe('1, 2, 3');
    })->with(['aliasedPosts', 'aliasedPostsWithAuthors']);

    function filteredStateFor(string $relationship, string $filterField, string $operator, mixed $value, AggregateFunction $function = AggregateFunction::COUNT_DISTINCT, int $userId = 1): mixed
    {
        $column = app(AggregateColumn::class)->make(new BtmTestUser, new ColumnData(
            field: 'id',
            label: 'Related',
            type: ColumnType::NUMBER,
            aggregateFunction: $function,
            relationship: $relationship,
            settings: new ColumnSettingsData(aggregateFilters: [[
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'expressions' => [[
                        'type' => 'field_expression',
                        'data' => ['field' => $filterField, 'operator' => $operator, 'value' => $value],
                    ]],
                ],
            ]]),
        ));

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mountedColumn = $table->getColumns()[$column->getName()];
        $mountedColumn->record(BtmTestUser::find($userId));

        return $mountedColumn->getState();
    }

    it('filters on a column only the pivot carries', function () {
        expect((int) filteredStateFor('projects', 'hours_worked', 'greater_than', 100))->toBe(1)
            ->and(filteredStateFor('projects', 'hours_worked', 'greater_than', 100, AggregateFunction::CONCATENATE))->toBe('1');
    });

    it('filters on the related column when the pivot declares a column of the same name', function () {
        expect(filteredStateFor('projectAssignments', 'id', 'equals', 3, AggregateFunction::CONCATENATE, userId: 2))->toBe('3');
    });

    it('filters on a column the aliased table shares with a joined table', function (string $relationship) {
        createTestPosts();

        expect((int) filteredStateFor($relationship, 'id', 'equals', 2))->toBe(1)
            ->and(filteredStateFor($relationship, 'id', 'equals', 2, AggregateFunction::CONCATENATE))->toBe('2');
    })->with(['aliasedPosts', 'aliasedPostsWithAuthors']);

    it('keeps the field bare when the column lookup fails', function () {
        createTestPosts();
        $connection = DB::connection();
        $connection->useDefaultSchemaGrammar();
        $grammar = $connection->getSchemaGrammar();
        $failingGrammar = Mockery::mock($grammar::class, [$connection])->makePartial();
        $failingGrammar->shouldReceive('compileColumns')->andThrow(new RuntimeException('information_schema is not readable'));
        $connection->setSchemaGrammar($failingGrammar);

        try {
            expect((int) pivotStateFor('title', AggregateFunction::COUNT_DISTINCT, 'posts'))->toBe(2);
        } finally {
            $connection->setSchemaGrammar($grammar);
        }
    });

    it('leaves an already-qualified filter field alone without a schema lookup', function () {
        $connection = DB::connection();
        $connection->useDefaultSchemaGrammar();
        $grammar = $connection->getSchemaGrammar();
        $lookups = 0;
        $countingGrammar = Mockery::mock($grammar::class, [$connection])->makePartial();
        $countingGrammar->shouldReceive('compileColumns')->andReturnUsing(function (...$args) use ($grammar, &$lookups) {
            $lookups++;

            return $grammar->compileColumns(...$args);
        });
        $connection->setSchemaGrammar($countingGrammar);

        $filterOn = fn (string $field): ColumnData => new ColumnData(
            field: 'id',
            label: 'Related',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            settings: new ColumnSettingsData(aggregateFilters: [[
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'expressions' => [[
                        'type' => 'field_expression',
                        'data' => ['field' => $field, 'operator' => 'equals', 'value' => 1],
                    ]],
                ],
            ]]),
        );

        try {
            $qualified = (new AggregateFilterApplier)->applyFilters(DB::table('test_projects as subq_related'), $filterOn('subq_related.name'));

            expect($lookups)->toBe(0)
                ->and($qualified->toSql())->toContain($connection->getQueryGrammar()->wrap('subq_related.name'));

            $bare = (new AggregateFilterApplier)->applyFilters(DB::table('test_projects as subq_related'), $filterOn('name'));

            expect($lookups)->toBe(1)
                ->and($bare->toSql())->toContain($connection->getQueryGrammar()->wrap('subq_related.name'));
        } finally {
            $connection->setSchemaGrammar($grammar);
        }
    });

    it('qualifies a column the related table gained after an earlier lookup', function () {
        config()->set('data-lens.cache.enabled', true);

        expect((int) pivotStateFor('is_lead', AggregateFunction::COUNT_DISTINCT, 'projectAssignments'))->toBe(2);

        Schema::table('test_projects', fn ($table) => $table->boolean('is_lead')->default(false));

        expect((int) pivotStateFor('is_lead', AggregateFunction::COUNT_DISTINCT, 'projectAssignments'))->toBe(1);
    });
});

describe('BelongsToMany aggregate query over a declared pivot column', function () {
    function aggregateRowFor(string $field, AggregateFunction $function, string $relationship, int $userId): mixed
    {
        $report = new CustomReport([
            'data_model' => BtmTestUser::class,
            'columns' => [[
                'field' => $field,
                'label' => 'Aggregate',
                'type' => ColumnType::NUMBER->value,
                'aggregate_function' => $function->value,
                'relationship' => $relationship,
                'classification' => ColumnClassification::AGGREGATE->value,
            ]],
        ]);

        return (new AggregateQueryModifier)->apply(BtmTestUser::query(), $report)->get()->firstWhere('id', $userId);
    }

    it('reads the related column when the pivot declares a column of the same name', function () {
        expect((int) aggregateRowFor('id', AggregateFunction::MAX, 'projectAssignments', 2)->project_assignments_max_id)->toBe(3);
    });

    it('reads a declared pivot column the related table does not have from the pivot', function () {
        expect((float) aggregateRowFor('hours_worked', AggregateFunction::SUM, 'projects', 1)->projects_sum_hours_worked)->toBe(200.75);
    });

    it('counts with a filter on a column only the pivot carries', function () {
        $report = new CustomReport([
            'data_model' => BtmTestUser::class,
            'columns' => [[
                'field' => 'id',
                'label' => 'Aggregate',
                'type' => ColumnType::NUMBER->value,
                'aggregate_function' => AggregateFunction::COUNT->value,
                'relationship' => 'projects',
                'classification' => ColumnClassification::AGGREGATE->value,
                'settings' => ['aggregateFilters' => [[
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'expressions' => [[
                            'type' => 'field_expression',
                            'data' => ['field' => 'hours_worked', 'operator' => 'greater_than', 'value' => 100],
                        ]],
                    ],
                ]]],
            ]],
        ]);

        $rows = (new AggregateQueryModifier)->apply(BtmTestUser::query(), $report)->get();

        expect($rows->pluck('projects_count', 'id')->all())->toBe([1 => 1, 2 => 1, 3 => 0]);
    });
});
