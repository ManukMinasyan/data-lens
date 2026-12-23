<?php

declare(strict_types=1);

use Livewire\Livewire;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Resources\CustomReportResource\Pages\CreateCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

function fallbackColumnState(array $fallback): array
{
    return [
        'uuid-fallback' => [
            'field' => 'fb_test',
            'label' => 'First Available Value',
            'type' => ColumnType::TEXT->value,
            'relationship' => null,
            'classification' => ColumnClassification::FALLBACK->value,
            'settings' => ['classification' => ColumnClassification::FALLBACK->value],
            'format' => [],
            'fallback' => $fallback,
        ],
    ];
}

function createReportComponent(array $columns)
{
    $user = User::factory()->create();
    test()->actingAs($user);

    return Livewire::test(CreateCustomReport::class)
        ->set('data.name', 'Fallback Report')
        ->set('data.data_model', Post::class)
        ->set('data.columns', $columns)
        ->call('create');
}

// The rule has to sit on a component Filament actually renders an error for.
// On the hidden `fallback` field the save was refused with nothing on screen.
test('an unconfigured fallback column reports its error on the visible label field', function (): void {
    createReportComponent(fallbackColumnState([]))
        ->assertHasFormErrors(['columns.uuid-fallback.label']);
});

test('a fallback column with an empty source list is rejected', function (): void {
    createReportComponent(fallbackColumnState(['sources' => [], 'treat_blank_as_missing' => true]))
        ->assertHasFormErrors(['columns.uuid-fallback.label']);
});

test('a configured fallback column passes validation', function (): void {
    createReportComponent(fallbackColumnState([
        'sources' => [
            ['type' => 'column', 'field' => 'title'],
            ['type' => 'literal', 'literal' => 'None'],
        ],
        'treat_blank_as_missing' => true,
    ]))->assertHasNoFormErrors(['columns.uuid-fallback.label']);
});

// The modal enforces two sources, but a report saved before that rule existed
// must stay editable rather than becoming impossible to re-save.
test('an already-saved single source column is not blocked by the form rule', function (): void {
    createReportComponent(fallbackColumnState([
        'sources' => [['type' => 'column', 'field' => 'title']],
        'treat_blank_as_missing' => true,
    ]))->assertHasNoFormErrors(['columns.uuid-fallback.label']);
});

test('a simple column is never held to the fallback rule', function (): void {
    createReportComponent([
        'uuid-simple' => [
            'field' => 'title',
            'label' => 'Title',
            'type' => ColumnType::TEXT->value,
            'relationship' => null,
            'classification' => ColumnClassification::SIMPLE->value,
            'settings' => ['classification' => ColumnClassification::SIMPLE->value],
            'format' => [],
            'fallback' => [],
        ],
    ])->assertHasNoFormErrors(['columns.uuid-simple.label']);
});

// Exclusions can change after a report is saved. A stale source must not lock
// the whole report: it renders NULL, and the modal refuses it on the next edit.
test('a fallback source that became excluded does not block saving the report', function (string $configKey, array $excluded, array $source): void {
    config()->set($configKey, $excluded);

    createReportComponent(fallbackColumnState([
        'sources' => [$source, ['type' => 'literal', 'literal' => 'None']],
        'treat_blank_as_missing' => true,
    ]))->assertHasNoFormErrors(['columns.uuid-fallback.fallback', 'columns.uuid-fallback.label']);
})->with([
    'excluded column' => ['data-lens.excluded_columns.global', ['content'], ['type' => 'column', 'field' => 'content']],
    'excluded relationship' => ['data-lens.excluded_relationships', ['user'], ['type' => 'column', 'relationship' => 'user', 'field' => 'name']],
]);

test('the fallback modal refuses an excluded source on the field being picked', function (array $source, ?string $error): void {
    config()->set('data-lens.excluded_columns.global', [...(array) config('data-lens.excluded_columns.global'), 'content']);
    config()->set('data-lens.excluded_relationships', ['user']);

    $saved = ['sources' => [['type' => 'column', 'field' => 'title'], ['type' => 'literal', 'literal' => 'None']], 'treat_blank_as_missing' => true];

    test()->actingAs(User::factory()->create());

    $component = Livewire::test(CreateCustomReport::class)
        ->set('data.name', 'Fallback Report')
        ->set('data.data_model', Post::class)
        ->set('data.columns', fallbackColumnState($saved))
        ->call('mountAction', 'configureFallbackSources', [], ['schemaComponent' => 'form.columns.uuid-fallback'])
        ->set('mountedActions.0.data.sources', [
            'picked' => ['type' => 'column', 'relationship' => null, 'literal' => null, ...$source],
            'last' => ['type' => 'literal', 'relationship' => null, 'field' => null, 'literal' => 'None'],
        ])
        ->call('callMountedAction');

    expect($component->errors()->first('mountedActions.0.data.sources.picked.field'))->toBe($error ?? '')
        ->and($component->get('data.columns.uuid-fallback.fallback.sources.0.field'))->toBe($error === null ? $source['field'] : 'title');
})->with([
    'excluded column' => [['field' => 'content'], "This field isn't available for this report."],
    'excluded relationship' => [['relationship' => 'user', 'field' => 'name'], "This relationship isn't available for this report."],
    'allowed column' => [['field' => 'published_at'], null],
]);
