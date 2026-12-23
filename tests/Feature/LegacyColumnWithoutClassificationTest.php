<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

// Reports saved before column classifications existed store relationship
// columns without one. Opening such a report for editing used to throw
// "ColumnClassification::from(): Argument #1 must be of type string, null given".
it('opens the edit form for a relationship column saved without a classification', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => Post::class,
        'name' => 'Legacy columns',
        'columns' => [
            ['field' => 'title', 'label' => 'Title', 'type' => 'text', 'relationship' => null, 'format' => []],
            ['field' => 'name', 'label' => 'Author', 'type' => 'text', 'relationship' => 'user', 'format' => []],
        ],
    ]);

    Livewire::test(ViewCustomReport::class, ['record' => $report->getKey()])
        ->mountAction('edit')
        ->assertHasNoErrors();
});

it('fills in a classification for legacy columns so the report can be saved again', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => Post::class,
        'name' => 'Legacy columns',
        'columns' => [
            ['field' => 'title', 'label' => 'Title', 'type' => 'text', 'relationship' => null, 'format' => []],
        ],
    ]);

    $component = Livewire::test(ViewCustomReport::class, ['record' => $report->getKey()])
        ->mountAction('edit');

    $columns = $component->get('mountedActions.0.data.columns');

    expect(collect($columns)->pluck('classification')->all())->toBe(['simple']);
});
