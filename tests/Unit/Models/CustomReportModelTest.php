<?php

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportRevision;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('CustomReport Model', function () {
    test('model uses correct table name from config', function () {
        $report = new CustomReport;
        expect($report->getTable())->toBe(config('data-lens.table_names.custom_reports'));
    });

    test('model does not set creator_id when no user is authenticated', function () {
        Auth::logout();

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'name' => 'Test Report',
            'data_model' => User::class,
            'creator_id' => $user->id, // Manually set
        ]);

        expect($report->creator_id)->toBe($user->id);
    });

    test('belongs to creator relationship works', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        expect($report->creator)->toBeInstanceOf(User::class);
        expect($report->creator->id)->toBe($user->id);
    });

    test('has many schedules relationship works', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        expect($report->schedules)->toHaveCount(1)
            ->and($report->schedules->first())->toBeInstanceOf(CustomReportSchedule::class)
            ->and($report->schedules->first()->id)->toBe($schedule->id);
    });

    test('belongs to many users relationship works', function () {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user1->id]);

        $report->users()->attach([$user1->id, $user2->id]);

        expect($report->users)->toHaveCount(2);
        expect($report->users->pluck('id')->toArray())->toContain($user1->id, $user2->id);
    });

    test('results relationship returns correct relation', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => User::class,
        ]);

        $relation = $report->results();
        expect($relation)->toBeInstanceOf(HasMany::class);
        expect($relation->getRelated())->toBeInstanceOf(User::class);
    });
});

describe('CustomReport drafts and revisions', function () {
    test('reports are created as saved, not draft', function () {
        $id = DB::table(config('data-lens.table_names.custom_reports'))->insertGetId([
            'name' => 'Plain',
            'data_model' => User::class,
            'columns' => '[]',
            'creator_id' => null,
        ]);
        $report = CustomReport::query()->findOrFail($id);

        expect($report->is_draft)->toBeFalse()
            ->and($report->isWorkingCopy())->toBeFalse();
    });

    test('a draft without an original is not a working copy', function () {
        $draft = CustomReport::factory()->draft()->createSimple();

        expect($draft->fresh()->is_draft)->toBeTrue()
            ->and($draft->fresh()->isWorkingCopy())->toBeFalse();
    });

    test('a working copy points at its original', function () {
        $original = CustomReport::factory()->createSimple();
        $copy = CustomReport::factory()->workingCopyOf($original)->createSimple();

        expect($copy->fresh()->is_draft)->toBeTrue()
            ->and($copy->fresh()->isWorkingCopy())->toBeTrue()
            ->and($copy->original->is($original))->toBeTrue()
            ->and($original->workingCopies->pluck('id')->all())->toBe([$copy->id]);
    });

    test('a working copy survives when its original is deleted', function () {
        $original = CustomReport::factory()->createSimple();
        $copy = CustomReport::factory()->workingCopyOf($original)->createSimple();

        $original->delete();

        expect($copy->fresh())->not->toBeNull()
            ->and($copy->fresh()->draft_of_id)->toBeNull();
    });

    test('revisions are ordered by id and cast to arrays', function () {
        $report = CustomReport::factory()->createSimple();

        $first = CustomReportRevision::query()->forceCreate([
            'id' => 20,
            'custom_report_id' => $report->id,
            'definition' => ['name' => 'First'],
            'change_summary' => ['Renamed'],
        ]);
        $second = CustomReportRevision::query()->forceCreate([
            'id' => 10,
            'custom_report_id' => $report->id,
            'definition' => ['name' => 'Second'],
            'change_summary' => [],
            'created_by' => 7,
        ]);

        $orders = $report->revisions()->toBase()->orders;

        expect($orders)->toHaveCount(1)
            ->and($orders[0]['column'])->toBe('id')
            ->and($orders[0]['direction'])->toBe('asc')
            ->and($report->revisions->pluck('id')->all())->toBe([10, 20])
            ->and($first->fresh()->definition)->toBe(['name' => 'First'])
            ->and($first->fresh()->change_summary)->toBe(['Renamed'])
            ->and($second->fresh()->created_by)->toBe(7)
            ->and($second->customReport->is($report))->toBeTrue();
    });

    test('revisions are deleted with their report', function () {
        $report = CustomReport::factory()->createSimple();
        CustomReportRevision::create([
            'custom_report_id' => $report->id,
            'definition' => [],
            'change_summary' => [],
        ]);

        $report->delete();

        expect(CustomReportRevision::query()->count())->toBe(0);
    });

    test('source_summary_id is cleared when the source summary is deleted', function () {
        $original = CustomReport::factory()->createSimple();
        $copy = CustomReport::factory()->workingCopyOf($original)->createSimple();
        $source = CustomReportSummary::factory()->create(['custom_report_id' => $original->id]);
        $copied = CustomReportSummary::factory()->create([
            'custom_report_id' => $copy->id,
            'source_summary_id' => $source->id,
        ]);

        expect($copied->sourceSummary->is($source))->toBeTrue();

        $source->delete();

        expect($copied->fresh())->not->toBeNull()
            ->and($copied->fresh()->source_summary_id)->toBeNull();
    });
});
