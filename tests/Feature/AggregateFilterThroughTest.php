<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\AggregateFilterExpressionContent;
use Padmission\DataLens\Filters\Table\Strategies\AggregateFilterStrategy;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function () {
    cleanDatabase();
    seedTestData();
});

afterEach(function (): void {
    Date::useDefault();
    Carbon::setTestNow();
});

function cleanDatabase(): void
{
    // Use Laravel's built-in method that works across all databases
    Schema::disableForeignKeyConstraints();

    DB::table('posts')->truncate();
    DB::table('users')->truncate();
    DB::table('countries')->truncate();

    Schema::enableForeignKeyConstraints();
}

function seedTestData(): void
{
    $usa = Country::create(['name' => 'USA', 'code' => 'US']);
    $uk = Country::create(['name' => 'UK', 'code' => 'UK']);
    $canada = Country::create(['name' => 'Canada', 'code' => 'CA']);

    $john = User::create(['name' => 'John', 'email' => 'john@example.com', 'country_id' => $usa->id, 'password' => 'password']);
    $jane = User::create(['name' => 'Jane', 'email' => 'jane@example.com', 'country_id' => $uk->id, 'password' => 'password']);
    $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'country_id' => $canada->id, 'password' => 'password']);

    Post::create(['title' => 'Post 1', 'content' => 'Content 1', 'user_id' => $john->id]);
    Post::create(['title' => 'Post 2', 'content' => 'Content 2', 'user_id' => $john->id]);
    Post::create(['title' => 'Post 3', 'content' => 'Content 3', 'user_id' => $jane->id]);
    Post::create(['title' => 'Post 4', 'content' => 'Content 4', 'user_id' => $bob->id]);
}

function createAggregateFilter(string $field, string $operator, mixed $value, string $aggregateFunction = 'SUM'): AggregateFilterExpression
{
    $filterData = new AggregateFilterExpressionContent(
        relationship: 'posts',
        field: $field,
        operator: $operator,
        value: $value,
        aggregateFunction: $aggregateFunction,
        settings: []
    );

    return new AggregateFilterExpression('aggregate_expression', $filterData);
}

function applyFilter(AggregateFilterExpression $filter): Collection
{
    $strategy = new AggregateFilterStrategy;
    $query = Country::query();
    $filteredQuery = $strategy->apply($query, $filter, Country::class);

    return $filteredQuery->get();
}

it('filters through relationships with SUM aggregation', function () {
    // Get the sum of post IDs for each country
    $countriesWithSum = Country::withSum('posts', 'id')->get();
    $sums = $countriesWithSum->keyBy('name')->map(fn ($country) => $country->posts_sum_id);

    expect($sums['USA'])->toBeGreaterThan(0);
    expect($sums['UK'])->toBeGreaterThan(0);
    expect($sums['Canada'])->toBeGreaterThan(0);

    // Filter countries where sum of post IDs is greater than UK's sum
    $threshold = $sums['UK'];
    $filter = createAggregateFilter('id', 'greater_than', $threshold, 'SUM');
    $filteredResults = applyFilter($filter);

    // Verify the correct countries are returned
    $expectedCount = $sums->filter(fn ($sum) => $sum > $threshold)->count();
    expect($filteredResults)->toHaveCount($expectedCount);

    foreach ($filteredResults as $country) {
        expect($sums[$country->name])->toBeGreaterThan($threshold);
    }
});

it('filters through relationships with COUNT aggregation', function () {
    // Verify our test data setup - each country has users with posts:
    // USA (1 user: John with 2 posts)
    // UK (1 user: Jane with 1 post)
    // Canada (1 user: Bob with 1 post)
    $postCounts = Country::withCount('posts')->get()->pluck('posts_count', 'name');

    expect($postCounts['USA'])->toBe(2);
    expect($postCounts['UK'])->toBe(1);
    expect($postCounts['Canada'])->toBe(1);

    // Create a filter for countries with exactly 1 post (through users)
    $filter = createAggregateFilter('id', 'equals', 1, 'COUNT');

    // Apply the filter
    $filteredResults = applyFilter($filter);

    // Should return UK and Canada (both have exactly 1 post)
    expect($filteredResults)->toHaveCount(2);

    $resultNames = $filteredResults->pluck('name')->toArray();
    expect($resultNames)->toContain('UK');
    expect($resultNames)->toContain('Canada');
    expect($resultNames)->not->toContain('USA'); // USA has 2 posts
});

it('returns no results when threshold is too high', function () {
    $impossibleThreshold = 999999;
    $filter = createAggregateFilter('id', 'greater_than', $impossibleThreshold, 'SUM');
    $filteredResults = applyFilter($filter);

    expect($filteredResults)->toHaveCount(0);
});

it('generates correct SQL for through relationship aggregation', function () {
    $filter = createAggregateFilter('id', 'greater_than', 5, 'SUM');
    $strategy = new AggregateFilterStrategy;
    $query = Country::query();
    $filteredQuery = $strategy->apply($query, $filter, Country::class);

    $sql = $filteredQuery->toSql();
    $bindings = $filteredQuery->getBindings();

    // Verify the SQL contains the correct structure
    expect($sql)->toContain('countries')
        ->and($sql)->toContain('users')
        ->and($sql)->toContain('posts')
        ->and($sql)->toContain('countries');

    // Check for SUM(posts.id) with driver-agnostic pattern allowing for quotes
    $sumPattern = '/SUM\s*\(\s*["`]?posts["`]?\.\s*["`]?id["`]?\s*\)/i';
    expect($sql)->toMatch($sumPattern);

    // Check bindings
    expect($bindings)->toHaveCount(1)
        ->and($bindings[0])->toBe(5);
});

it('handles different aggregate functions correctly', function () {
    // Test with AVG
    $avgFilter = createAggregateFilter('id', 'greater_than', 2, 'AVG');
    $avgResults = applyFilter($avgFilter);

    // Test with MIN
    $minFilter = createAggregateFilter('id', 'equals', 1, 'MIN');
    $minResults = applyFilter($minFilter);

    // Test with MAX
    $maxFilter = createAggregateFilter('id', 'less_than', 5, 'MAX');
    $maxResults = applyFilter($maxFilter);

    // Each filter should work without throwing exceptions
    expect($avgResults)->toBeInstanceOf(Collection::class);
    expect($minResults)->toBeInstanceOf(Collection::class);
    expect($maxResults)->toBeInstanceOf(Collection::class);
});

it('correctly filters with COUNT(*) when using wildcard field', function () {
    // Using '*' as field should generate COUNT(*)
    $filter = createAggregateFilter('*', 'equals', 1, 'COUNT');

    $strategy = new AggregateFilterStrategy;
    $query = Country::query();
    $filteredQuery = $strategy->apply($query, $filter, Country::class);

    $sql = $filteredQuery->toSql();

    // Verify it uses COUNT(*) not COUNT(posts.*)
    expect($sql)->toContain('COUNT(*)');
    expect($sql)->not->toContain('COUNT(posts.*)');

    // Should still return correct results
    $results = $filteredQuery->get();
    expect($results)->toHaveCount(2);
    expect($results->pluck('name')->toArray())->toContain('UK', 'Canada');
});

it('counts every related record in the previous period for last week, last month and last year', function (string $now, string $operator, array $insideDates, array $outsideDates, bool $immutableDates): void {
    if ($immutableDates) {
        Date::use(CarbonImmutable::class);
    }

    Carbon::setTestNow($now);

    $country = Country::create(['name' => 'Period', 'code' => 'PD']);
    $user = User::create(['name' => 'Pat', 'email' => 'pat@example.com', 'country_id' => $country->id, 'password' => 'password']);

    foreach ([...$insideDates, ...$outsideDates] as $index => $date) {
        Post::forceCreate(['title' => "Dated {$index}", 'content' => 'Content', 'user_id' => $user->id, 'created_at' => $date]);
    }

    $filter = new AggregateFilterExpression('aggregate_expression', new AggregateFilterExpressionContent(
        relationship: 'posts',
        field: 'id',
        operator: 'equals',
        value: count($insideDates),
        aggregateFunction: 'COUNT',
        settings: [
            'aggregate_filters' => [[
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'conditions' => [[
                        'type' => 'field_expression',
                        'data' => ['field' => 'created_at', 'operator' => $operator, 'value' => null],
                    ]],
                ],
            ]],
        ],
    ));

    expect(applyFilter($filter)->pluck('name')->all())->toBe(['Period']);
})->with([
    'last week' => ['2026-11-10 12:00:00', 'last_week', ['2026-11-02 08:00:00', '2026-11-05 08:00:00', '2026-11-08 08:00:00'], ['2026-11-01 08:00:00', '2026-11-09 08:00:00']],
    'last month' => ['2026-11-10 12:00:00', 'last_month', ['2026-10-01 08:00:00', '2026-10-15 08:00:00', '2026-10-31 08:00:00'], ['2026-09-30 08:00:00', '2026-11-01 08:00:00']],
    'last year' => ['2026-11-10 12:00:00', 'last_year', ['2025-01-01 08:00:00', '2025-06-15 08:00:00', '2025-12-31 08:00:00'], ['2024-12-31 08:00:00', '2026-01-01 08:00:00']],
    'last month on the 31st' => ['2026-03-31 12:00:00', 'last_month', ['2026-02-01 08:00:00', '2026-02-15 08:00:00', '2026-02-28 08:00:00'], ['2026-01-31 08:00:00', '2026-03-01 08:00:00']],
])->with([
    'regular dates' => false,
    'immutable dates' => true,
]);

it('takes both ends of the previous period from one moment when the clock crosses midnight', function (string $operator, string $beforeMidnight, string $afterMidnight, array $postDates): void {
    $country = Country::create(['name' => 'Period', 'code' => 'PD']);
    $user = User::create(['name' => 'Pat', 'email' => 'pat@example.com', 'country_id' => $country->id, 'password' => 'password']);

    foreach ($postDates as $index => $date) {
        Post::forceCreate(['title' => "Dated {$index}", 'content' => 'Content', 'user_id' => $user->id, 'created_at' => $date]);
    }

    $calls = 0;
    Carbon::setTestNow(function () use (&$calls, $beforeMidnight, $afterMidnight): DateTimeImmutable {
        return new DateTimeImmutable(++$calls % 2 === 1 ? $beforeMidnight : $afterMidnight);
    });

    $filter = new AggregateFilterExpression('aggregate_expression', new AggregateFilterExpressionContent(
        relationship: 'posts',
        field: 'id',
        operator: 'equals',
        value: 1,
        aggregateFunction: 'COUNT',
        settings: [
            'aggregate_filters' => [[
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'conditions' => [[
                        'type' => 'field_expression',
                        'data' => ['field' => 'created_at', 'operator' => $operator, 'value' => null],
                    ]],
                ],
            ]],
        ],
    ));

    expect(applyFilter($filter)->pluck('name')->all())->toBe(['Period']);
})->with([
    'last week' => ['last_week', '2026-11-08 23:59:59.999999', '2026-11-09 00:00:00', ['2026-10-28 08:00:00', '2026-11-04 08:00:00']],
    'last month' => ['last_month', '2026-10-31 23:59:59.999999', '2026-11-01 00:00:00', ['2026-09-15 08:00:00', '2026-10-15 08:00:00']],
    'last year' => ['last_year', '2025-12-31 23:59:59.999999', '2026-01-01 00:00:00', ['2024-06-15 08:00:00', '2025-06-15 08:00:00']],
]);
