<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithAssignedOrders;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

function summaryCacheKeyFor(CustomReportSummary $summary): string
{
    $service = app(SummaryDataService::class);

    return (new ReflectionMethod($service, 'summaryCacheKey'))->invoke($service, $summary->fresh());
}

function summaryOnOrders(User $creator): CustomReportSummary
{
    $report = CustomReport::factory()->create([
        'creator_id' => $creator->id,
        'data_model' => Order::class,
        'columns' => [['field' => 'id', 'label' => 'ID', 'type' => 'text', 'classification' => 'simple']],
    ]);

    return CustomReportSummary::query()->create([
        'custom_report_id' => $report->id,
        'name' => 'Orders',
        'configuration' => ['type' => 'simple', 'columns' => [], 'group_by' => []],
    ]);
}

afterEach(function (): void {
    Order::clearBootedModels();
});

it('shares one cached result between viewers whose queries match', function (): void {
    $owner = User::factory()->create();
    $summary = summaryOnOrders($owner);

    $this->actingAs($owner);
    $ownerKey = summaryCacheKeyFor($summary);

    $this->actingAs(User::factory()->create());

    expect(summaryCacheKeyFor($summary))->toBe($ownerKey)
        ->and($ownerKey)->toStartWith("summary_{$summary->id}_data:q_")
        ->and($ownerKey)->not->toContain(':user_');
});

it('separates viewers a host global scope narrows to different rows', function (): void {
    Order::addGlobalScope('own_orders', fn (Builder $query) => $query->where('user_id', auth()->id()));

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $summary = summaryOnOrders($owner);

    $this->actingAs($owner);
    $ownerKey = summaryCacheKeyFor($summary);

    $this->actingAs($viewer);

    expect(summaryCacheKeyFor($summary))->not->toBe($ownerKey);
});

it('separates viewers a scope on a related model narrows differently', function (): void {
    User::addGlobalScope('visible_users', fn (Builder $query) => $query->where('id', '>=', auth()->id()));

    try {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $summary = summaryOnOrders($owner);
        $summary->update(['configuration' => ['grouping' => ['columns' => [['field_name' => 'user.name']]], 'aggregations' => []]]);

        $this->actingAs($owner);
        $ownerKey = summaryCacheKeyFor($summary);

        $this->actingAs($viewer);

        expect(summaryCacheKeyFor($summary))->not->toBe($ownerKey);
    } finally {
        User::clearBootedModels();
    }
});

it('separates viewers in different timezones', function (): void {
    $owner = User::factory()->create();
    $summary = summaryOnOrders($owner);
    $this->actingAs($owner);

    config()->set('data-lens.timezone.default', 'UTC');
    $utcKey = summaryCacheKeyFor($summary);

    config()->set('data-lens.timezone.default', 'America/Chicago');

    expect(summaryCacheKeyFor($summary))->not->toBe($utcKey);
});

it('keeps one result per viewer when summary_per_user is on', function (): void {
    config()->set('data-lens.cache.summary_per_user', true);

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $summary = summaryOnOrders($owner);

    $this->actingAs($owner);
    $ownerKey = summaryCacheKeyFor($summary);

    $this->actingAs($viewer);

    expect(summaryCacheKeyFor($summary))->not->toBe($ownerKey)
        ->and($ownerKey)->toEndWith(':user_' . $owner->getKey());
});

it('separates viewers whose scope bindings are binary strings', function (): void {
    Order::addGlobalScope('owner_binary', fn (Builder $query) => $query->where('user_id', '!=', "\xff\xfe" . auth()->id()));

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $summary = summaryOnOrders($owner);

    $this->actingAs($owner);
    $ownerKey = summaryCacheKeyFor($summary);

    $this->actingAs($viewer);

    expect(summaryCacheKeyFor($summary))->not->toBe($ownerKey);
});

it('separates viewers a relation method narrows differently', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();

    $report = CustomReport::factory()->create([
        'creator_id' => $owner->id,
        'data_model' => UserWithAssignedOrders::class,
        'columns' => [['field' => 'id', 'label' => 'ID', 'type' => 'text', 'classification' => 'simple']],
    ]);
    $summary = CustomReportSummary::query()->create([
        'custom_report_id' => $report->id,
        'name' => 'Assigned',
        'configuration' => ['grouping' => ['columns' => [['field_name' => 'assignedOrders.status']]], 'aggregations' => []],
    ]);

    $this->actingAs($owner);
    $ownerKey = summaryCacheKeyFor($summary);

    $this->actingAs($viewer);

    expect(summaryCacheKeyFor($summary))->not->toBe($ownerKey);
});
