<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\RelationshipValidator;
use Padmission\DataLens\Tests\Fixtures\Models\Post;

test('fallback is a classification', function (): void {
    expect(ColumnClassification::from('fallback'))->toBe(ColumnClassification::FALLBACK);
});

test('every classification resolves a label and a description', function (ColumnClassification $classification): void {
    expect($classification->getLabel())->toBeString()->not->toBeEmpty()
        ->and($classification->getDescription())->toBeString()->not->toBeEmpty();
})->with(ColumnClassification::cases());

test('relationship validation handles every classification without an unhandled match', function (ColumnClassification $classification): void {
    $validator = new RelationshipValidator(new ModelService);

    expect(fn (): bool => $validator->validateForClassification('user', Post::class, $classification))
        ->not->toThrow(UnhandledMatchError::class);
})->with(ColumnClassification::cases());

test('fallback columns are never invalidated by the column-level relationship', function (): void {
    $validator = new RelationshipValidator(new ModelService);

    expect($validator->validateForClassification('user', Post::class, ColumnClassification::FALLBACK))->toBeTrue();
});
