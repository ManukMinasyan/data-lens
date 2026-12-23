<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Policies\AllowAllCustomReportPolicy;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

it('denies another users report on the view page', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    $this->actingAs($stranger);

    expect(Livewire::test(ViewCustomReport::class, ['record' => $report->getKey()])->html())
        ->toContain('<title>Forbidden</title>');
});

it('lets a host policy that grants view open any report', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);

    Gate::policy(CustomReport::class, AllowAllCustomReportPolicy::class);

    $this->actingAs($stranger);

    Livewire::test(ViewCustomReport::class, ['record' => $report->getKey()])
        ->assertSuccessful();
});

it('does not list another users report on the index page', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $theirs = CustomReport::factory()->createSimple([
        'creator_id' => $owner->id,
        'name' => 'Owner Only Report',
    ]);
    $mine = CustomReport::factory()->createSimple([
        'creator_id' => $stranger->id,
        'name' => 'Stranger Own Report',
    ]);

    $this->actingAs($stranger);

    Livewire::test(ListCustomReports::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs]);
});
