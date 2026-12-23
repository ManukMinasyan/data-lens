<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Filters\Builder\FieldCatalog;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Tests\Fixtures\Models\PostWithMissingForeignKey;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    CacheManager::clear();
    FieldCatalog::flush();
});

it('leaves a belongs-to relationship whose foreign key column is missing out of the picker', function (): void {
    $keys = array_column(FieldCatalog::relationships(PostWithMissingForeignKey::class), 'key');

    expect($keys)->toContain('user')
        ->not->toContain('reviewer');
});

it('keeps offering that relationship everywhere else', function (): void {
    expect(ModelService::getRelationships(PostWithMissingForeignKey::class, 'all'))->toHaveKey('reviewer')
        ->and(FieldCatalog::relationshipPathLabel(PostWithMissingForeignKey::class, ['reviewer']))->toBe('Reviewer');
});

it('checks every relationship a panel offers, even after another panel cached fewer', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    config()->set('data-lens.excluded_relationships', ['reviewer']);
    FieldCatalog::relationships(PostWithMissingForeignKey::class);

    // A panel that offers the relationship the first one left out.
    Filament::setCurrentPanel(Filament::getPanel('test'));
    config()->set('data-lens.excluded_relationships', []);
    FieldCatalog::flush();

    expect(ModelService::getRelationships(PostWithMissingForeignKey::class, 'all'))->toHaveKey('reviewer')
        ->and(array_column(FieldCatalog::relationships(PostWithMissingForeignKey::class), 'key'))->not->toContain('reviewer');
});
