<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Padmission\DataLens\Builder\DataLensRenderHook;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Resources\CustomReportResource\Pages\CreateCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('puts host content in a describe tab beside the new report form', function (): void {
    FilamentView::registerRenderHook(DataLensRenderHook::CREATE_PAGE_START, fn (): string => 'host-create-marker');

    Livewire::test(CreateCustomReport::class)
        ->assertSeeInOrder(['Describe it', 'Build it yourself', 'host-create-marker', 'Data Model']);
});

it('shows the plain new report form without mode tabs when no host adds content', function (): void {
    Livewire::test(CreateCustomReport::class)
        ->assertSee('Data Model')
        ->assertDontSee('Describe it')
        ->assertDontSee('Build it yourself');
});

it('shows the plain new report form when the host renders nothing for this user', function (): void {
    FilamentView::registerRenderHook(DataLensRenderHook::CREATE_PAGE_START, fn (): string => "  \n");

    Livewire::test(CreateCustomReport::class)
        ->assertSee('Data Model')
        ->assertDontSee('Describe it');
});

it('renders the host content once', function (): void {
    $renders = 0;

    FilamentView::registerRenderHook(DataLensRenderHook::CREATE_PAGE_START, function () use (&$renders): string {
        $renders++;

        return 'host-create-marker';
    });

    Livewire::test(CreateCustomReport::class);

    expect($renders)->toBe(1);
});

it('keeps the form, its submit action and its footer actions on the new report form', function (): void {
    Livewire::test(CreateCustomReport::class)
        ->assertSee('Data Model')
        ->assertSee('Create')
        ->assertSee('Cancel');
});

it('renders host header actions on the report list only', function (): void {
    FilamentView::registerRenderHook(DataLensRenderHook::REPORT_LIST_HEADER_ACTIONS, fn (): string => 'host-list-marker');

    $report = CustomReport::factory()->createSimple(['creator_id' => $this->user->getKey()]);

    $this->get(CustomReportResource::getUrl('index'))->assertSuccessful()->assertSee('host-list-marker');
    $this->get(CustomReportResource::getUrl('view', ['record' => $report]))->assertSuccessful()->assertDontSee('host-list-marker');
});

it('renders a host list hook registered with the list page scope', function (): void {
    FilamentView::registerRenderHook(
        DataLensRenderHook::REPORT_LIST_HEADER_ACTIONS,
        fn (): string => 'scoped-list-marker',
        scopes: ListCustomReports::class,
    );

    $this->get(CustomReportResource::getUrl('index'))->assertSuccessful()->assertSee('scoped-list-marker');
});

it('skips a host list hook registered for another page', function (): void {
    FilamentView::registerRenderHook(
        DataLensRenderHook::REPORT_LIST_HEADER_ACTIONS,
        fn (): string => 'other-page-marker',
        scopes: ViewCustomReport::class,
    );

    $this->get(CustomReportResource::getUrl('index'))->assertSuccessful()->assertDontSee('other-page-marker');
});

it('keeps the list hook when a host subclasses the list page', function (): void {
    $page = new class extends ListCustomReports {};

    expect($page->getRenderHookScopes())->toContain(ListCustomReports::class);
});
