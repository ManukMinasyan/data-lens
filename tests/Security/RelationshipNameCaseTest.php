<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportDefinitionValidator;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 2));
    Filament::setCurrentPanel(Filament::getPanel('test'));
    DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);
});

function relationshipColumnDefinition(string $relationship): ReportDefinition
{
    return ReportDefinition::from([
        'name' => 'Case variant',
        'data_model' => User::class,
        'columns' => [[
            'field' => 'name',
            'relationship' => $relationship,
            'label' => 'Related',
            'type' => ColumnType::TEXT->value,
            'classification' => ColumnClassification::SIMPLE->value,
        ]],
    ]);
}

it('refuses a case variant of an excluded relationship', function (string $variant): void {
    config()->set('data-lens.excluded_relationships', ['country']);

    expect(ModelService::isRelationshipAllowed(User::class, $variant))->toBeFalse()
        ->and(fn () => app(ReportDefinitionValidator::class)->validate(relationshipColumnDefinition($variant), null))
        ->toThrow(InvalidReportDefinition::class);
})->with(['country', 'Country', 'COUNTRY', 'cOuNtRy']);

it('treats configured relationship lists without regard to case', function (): void {
    config()->set('data-lens.excluded_relationships', ['Country']);

    expect(ModelService::isRelationshipAllowed(User::class, 'country'))->toBeFalse()
        ->and(array_key_exists('country', ModelService::getRelationships(User::class)))->toBeFalse();
});

it('only resolves a relation by its declared spelling', function (): void {
    expect(ModelService::resolveRelation(User::class, 'country'))->not->toBeNull()
        ->and(ModelService::resolveRelation(User::class, 'Country'))->toBeNull()
        ->and(ModelService::isRelationshipAllowed(User::class, 'Country'))->toBeFalse();
});
