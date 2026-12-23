<?php

use Filament\Tables\Columns\TextColumn;
use Livewire\Livewire;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ManageCustomReportSchedules;
use Padmission\DataLens\Tests\Fixtures\Models\User;

/*
 * A host application may apply a global searchable()/sortable() default to every TextColumn.
 * Columns that are computed in PHP, or that alias a relationship aggregate, must opt out
 * explicitly: an aggregate alias is never valid in a WHERE clause, and a computed value has no
 * column to ORDER BY, so the table throws SQLSTATE[42S22] as soon as it is sorted or searched.
 */
function withHostSearchableSortableDefault(Closure $during): mixed
{
    return TextColumn::configureUsing(
        fn (TextColumn $column) => $column->searchable()->sortable(),
        $during,
    );
}

test('the computed api status column opts out of a host searchable and sortable default', function () {
    $this->actingAs(User::factory()->create());

    $column = withHostSearchableSortableDefault(
        fn () => Livewire::test(ListCustomReports::class)->instance()->getTable()->getColumn('api_enabled'),
    );

    expect($column->isSortable())->toBeFalse()
        ->and($column->isSearchable())->toBeFalse();
});

test('the schedule columns opt out of a host searchable and sortable default', function () {
    config()->set('data-lens.scheduling.enabled', true);
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
    ]);

    $table = withHostSearchableSortableDefault(
        fn () => Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
            ->instance()
            ->getTable(),
    );

    // recurrence_description is rendered from the rrule, so it can be searched through a real
    // query but never ordered by a column of that name.
    expect($table->getColumn('recurrence_description')->isSortable())->toBeFalse()
        ->and($table->getColumn('recurrence_description')->isSearchable())->toBeTrue();

    // recipients_count is a withCount alias: valid in ORDER BY, never in WHERE.
    expect($table->getColumn('recipients_count')->isSearchable())->toBeFalse();
});
