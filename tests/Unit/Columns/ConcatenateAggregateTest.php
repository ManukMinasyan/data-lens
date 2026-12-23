<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumn;
use Padmission\DataLens\Contracts\HasDataLensVirtualColumns;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\ColumnSettingsData;
use Padmission\DataLens\Data\VirtualColumnDefinition;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\MinimalTableProvider;

uses(RefreshDatabase::class);

class ConcatTestUser extends Model
{
    protected $table = 'concat_test_users';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function tags()
    {
        return $this->belongsToMany(ConcatTestTag::class, 'concat_test_user_tags', 'user_id', 'tag_id');
    }

    public function orderedTags()
    {
        return $this->belongsToMany(ConcatTestTag::class, 'concat_test_user_tags', 'user_id', 'tag_id')
            ->orderBy('category');
    }

    public function posts()
    {
        return $this->hasMany(ConcatTestPost::class, 'user_id');
    }
}

class ConcatTestTag extends Model implements HasDataLensVirtualColumns
{
    protected $table = 'concat_test_tags';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function users()
    {
        return $this->belongsToMany(ConcatTestUser::class, 'concat_test_user_tags', 'tag_id', 'user_id');
    }

    public static function dataLensVirtualColumns(): array
    {
        return [
            'display_name' => VirtualColumnDefinition::make('display_name')
                ->label('Display Name')
                ->type(ColumnType::TEXT)
                ->expression(fn (string $table): string => "concat('Tag: ', {$table}.name)"),
        ];
    }
}

class ConcatTestPost extends Model
{
    protected $table = 'concat_test_posts';

    protected $guarded = ['id'];

    public $timestamps = false;

    public function user()
    {
        return $this->belongsTo(ConcatTestUser::class, 'user_id');
    }
}

beforeEach(function () {
    Schema::create('concat_test_users', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('email');
    });

    Schema::create('concat_test_tags', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('category')->nullable();
    });

    Schema::create('concat_test_user_tags', function ($table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('tag_id');
    });

    Schema::create('concat_test_posts', function ($table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('title');
        $table->string('status');
    });

    ConcatTestUser::insert([
        ['name' => 'John Doe', 'email' => 'john@example.com'],
        ['name' => 'Jane Smith', 'email' => 'jane@example.com'],
        ['name' => 'Bob Johnson', 'email' => 'bob@example.com'],
    ]);

    ConcatTestTag::insert([
        ['name' => 'PHP', 'category' => 'Programming'],
        ['name' => 'Laravel', 'category' => 'Framework'],
        ['name' => 'JavaScript', 'category' => 'Programming'],
        ['name' => 'Vue', 'category' => 'Framework'],
    ]);

    $user1 = ConcatTestUser::find(1);
    $user1->tags()->attach([1, 2]); // PHP, Laravel

    $user2 = ConcatTestUser::find(2);
    $user2->tags()->attach([1, 3, 4]); // PHP, JavaScript, Vue

    // User 3 has no tags

    ConcatTestPost::insert([
        ['user_id' => 1, 'title' => 'Post A', 'status' => 'published'],
        ['user_id' => 1, 'title' => 'Post B', 'status' => 'draft'],
        ['user_id' => 1, 'title' => 'Post C', 'status' => 'published'],
        ['user_id' => 2, 'title' => 'Post D', 'status' => 'published'],
    ]);
});

afterEach(function () {
    Schema::dropIfExists('concat_test_posts');
    Schema::dropIfExists('concat_test_user_tags');
    Schema::dropIfExists('concat_test_tags');
    Schema::dropIfExists('concat_test_users');
});

it('concatenates related BelongsToMany values', function () {
    $columnData = new ColumnData(
        field: 'name',
        label: 'Tags',
        type: ColumnType::TEXT,
        aggregateFunction: AggregateFunction::CONCATENATE,
        relationship: 'tags'
    );

    $aggregateColumn = app(AggregateColumn::class);
    $column = $aggregateColumn->make(new ConcatTestUser, $columnData);

    // Mount column to table (required by Filament)
    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);
    $mountedColumn = $table->getColumns()['tags_concat_values_name'];

    $user = ConcatTestUser::find(1);
    $mountedColumn->record($user);
    $state = $mountedColumn->getState();

    expect($state)->toContain('PHP')
        ->and($state)->toContain('Laravel');
});

it('concatenates related values when the relationship carries a default ordering', function () {
    $columnData = new ColumnData(
        field: 'name',
        label: 'Ordered Tags',
        type: ColumnType::TEXT,
        aggregateFunction: AggregateFunction::CONCATENATE,
        relationship: 'orderedTags'
    );

    $aggregateColumn = app(AggregateColumn::class);
    $column = $aggregateColumn->make(new ConcatTestUser, $columnData);

    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);
    $mountedColumn = $table->getColumns()[$column->getName()];

    $user = ConcatTestUser::find(1); // PHP (Programming), Laravel (Framework)
    $mountedColumn->record($user);

    $state = $mountedColumn->getState();

    expect($state)->toContain('PHP')
        ->and($state)->toContain('Laravel');
});

it('returns null when no related records exist', function () {
    $columnData = new ColumnData(
        field: 'name',
        label: 'Tags',
        type: ColumnType::TEXT,
        aggregateFunction: AggregateFunction::CONCATENATE,
        relationship: 'tags'
    );

    $aggregateColumn = app(AggregateColumn::class);
    $column = $aggregateColumn->make(new ConcatTestUser, $columnData);

    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);
    $mountedColumn = $table->getColumns()['tags_concat_values_name'];

    $user = ConcatTestUser::find(3); // Bob has no tags
    $mountedColumn->record($user);
    $state = $mountedColumn->getState();

    expect($state)->toBeNull();
});

it('removes duplicate values from HasMany', function () {
    $columnData = new ColumnData(
        field: 'status',
        label: 'Post Statuses',
        type: ColumnType::TEXT,
        aggregateFunction: AggregateFunction::CONCATENATE,
        relationship: 'posts'
    );

    $aggregateColumn = app(AggregateColumn::class);
    $column = $aggregateColumn->make(new ConcatTestUser, $columnData);

    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);
    $mountedColumn = $table->getColumns()['posts_concat_values_status'];

    // User 1 has posts with statuses: published, draft, published
    $user = ConcatTestUser::find(1);
    $mountedColumn->record($user);
    $state = $mountedColumn->getState();

    // Should contain both statuses but not duplicate "published"
    expect($state)->toContain('published')
        ->and($state)->toContain('draft')
        ->and(substr_count($state, 'published'))->toBe(1);
});

it('filters values when aggregate filters are applied', function () {
    $settings = new ColumnSettingsData(
        aggregateFilters: [
            [
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'expressions' => [
                        [
                            'type' => 'field_expression',
                            'data' => [
                                'field' => 'category',
                                'operator' => 'equals',
                                'value' => 'Framework',
                            ],
                        ],
                    ],
                ],
            ],
        ]
    );

    $columnData = new ColumnData(
        field: 'name',
        label: 'Framework Tags',
        type: ColumnType::TEXT,
        aggregateFunction: AggregateFunction::CONCATENATE,
        relationship: 'tags',
        settings: $settings
    );

    $aggregateColumn = app(AggregateColumn::class);
    $column = $aggregateColumn->make(new ConcatTestUser, $columnData);

    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);
    $mountedColumn = $table->getColumns()['tags_concat_values_name'];

    // User 1 has PHP (Programming) and Laravel (Framework)
    // With filter category=Framework, should only show Laravel
    $user = ConcatTestUser::find(1);
    $mountedColumn->record($user);
    $state = $mountedColumn->getState();

    expect($state)->toBe('Laravel');
});

it('concatenates a virtual column of the related model', function () {
    $columnData = new ColumnData(
        field: 'virtual::display_name',
        label: 'Tag Display Names',
        type: ColumnType::TEXT,
        aggregateFunction: AggregateFunction::CONCATENATE,
        relationship: 'tags'
    );

    $aggregateColumn = app(AggregateColumn::class);
    $column = $aggregateColumn->make(new ConcatTestUser, $columnData);

    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);
    $mountedColumn = $table->getColumns()[$columnData->getFullName()];

    $user = ConcatTestUser::find(1); // tags: PHP, Laravel
    $mountedColumn->record($user);
    $state = $mountedColumn->getState();

    expect($state)->toContain('Tag: PHP')
        ->and($state)->toContain('Tag: Laravel');
});

it('counts distinct virtual column values of the related model', function () {
    $columnData = new ColumnData(
        field: 'virtual::display_name',
        label: 'Distinct Tag Display Names',
        type: ColumnType::TEXT,
        aggregateFunction: AggregateFunction::COUNT_DISTINCT,
        relationship: 'tags'
    );

    $aggregateColumn = app(AggregateColumn::class);
    $column = $aggregateColumn->make(new ConcatTestUser, $columnData);

    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);
    $mountedColumn = $table->getColumns()[$columnData->getFullName()];

    $user = ConcatTestUser::find(2); // tags: PHP, JavaScript, Vue

    // A second tag whose name resolves to the same display_name ("Tag: PHP")
    // makes the raw row count (4) exceed the distinct count (3), so this test
    // fails if distinct deduplication is ever removed.
    $duplicateTagId = ConcatTestTag::insertGetId(['name' => 'PHP', 'category' => 'Programming']);
    $user->tags()->attach($duplicateTagId);

    $mountedColumn->record($user);
    $state = $mountedColumn->getState();

    expect((int) $state)->toBe(3);
});
