<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

it('can create a custom report using the factory', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'name' => 'Test Report via Factory',
        'creator_id' => $user->id,
    ]);

    expect($report->name)->toBe('Test Report via Factory');
    expect($report->data_model)->toBe(User::class);
    expect($report->creator_id)->toBe($user->id);
    expect($report->id)->toBeGreaterThan(0);
});

it('can retrieve a custom report and access basic properties', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple([
        'name' => 'Retrieval Test Report',
        'creator_id' => $user->id,
    ]);

    $retrievedReport = CustomReport::find($report->id);

    expect($retrievedReport)->not->toBeNull();
    expect($retrievedReport->name)->toBe('Retrieval Test Report');
    expect($retrievedReport->data_model)->toBe(User::class);
    expect($retrievedReport->creator_id)->toBe($user->id);
});

it('belongs to a creator user', function () {
    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    expect($report->creator)->toBeInstanceOf(User::class);
    expect($report->creator->id)->toBe($user->id);
});

it('uses the real package migration with all tables', function () {
    expect(Schema::hasTable('custom_reports'))->toBeTrue();
    expect(Schema::hasTable('custom_report_user'))->toBeTrue();
    expect(Schema::hasTable('custom_report_schedules'))->toBeTrue();
    expect(Schema::hasTable('custom_report_schedule_history'))->toBeTrue();
    expect(Schema::hasTable('custom_report_schedule_recipients'))->toBeTrue();

    expect(Schema::hasColumns('custom_reports', [
        'id', 'name', 'data_model', 'columns', 'filters', 'settings', 'creator_id', 'created_at', 'updated_at',
    ]))->toBeTrue();

    expect(Schema::hasColumn('custom_reports', 'columns'))->toBeTrue();
    expect(Schema::hasColumn('custom_reports', 'filters'))->toBeTrue();
    expect(Schema::hasColumn('custom_reports', 'settings'))->toBeTrue();
});

it('can create multiple reports using the factory', function () {
    $user1 = User::factory()->create();
    $user2 = User::factory()->create();

    $report1 = CustomReport::factory()->createSimple([
        'name' => 'User 1 Report',
        'creator_id' => $user1->id,
    ]);

    $report2 = CustomReport::factory()->createSimple([
        'name' => 'User 2 Report',
        'creator_id' => $user2->id,
    ]);

    expect($report1->creator_id)->toBe($user1->id);
    expect($report2->creator_id)->toBe($user2->id);
    expect($report1->name)->toBe('User 1 Report');
    expect($report2->name)->toBe('User 2 Report');

    expect(CustomReport::count())->toBe(2);
});

it('factory creates reports with proper default values', function () {
    $user = User::factory()->create();

    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    expect($report->data_model)->toBe(User::class);
    expect($report->name)->toContain('Report');
    expect($report->creator_id)->toBe($user->id);
});
