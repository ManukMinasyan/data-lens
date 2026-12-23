<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\RelationshipValidator;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\SubclassedRelationModel;
use Padmission\DataLens\Tests\Fixtures\Models\User;

/**
 * Builds a validator whose ModelService resolves the given relationship to a fixed type.
 */
function relationshipValidatorFor(?string $relationshipType): RelationshipValidator
{
    $modelService = Mockery::mock(ModelService::class);
    $modelService->shouldReceive('getRelationshipType')->andReturn($relationshipType);

    return new RelationshipValidator($modelService);
}

describe('aggregate classification', function () {
    it('accepts to-many relationships as aggregate', function (string $relationshipType) {
        expect(
            relationshipValidatorFor($relationshipType)
                ->validateForClassification('roles', 'App\\Models\\User', ColumnClassification::AGGREGATE)
        )->toBeTrue();
    })->with([
        'HasMany' => [HasMany::class],
        'HasManyThrough' => [HasManyThrough::class],
        'BelongsToMany' => [BelongsToMany::class],
        'MorphMany' => [MorphMany::class],
        'MorphToMany' => [MorphToMany::class],
    ]);

    it('rejects to-one relationships as aggregate', function (string $relationshipType) {
        expect(
            relationshipValidatorFor($relationshipType)
                ->validateForClassification('tenant', 'App\\Models\\User', ColumnClassification::AGGREGATE)
        )->toBeFalse();
    })->with([
        'BelongsTo' => [BelongsTo::class],
        'HasOne' => [HasOne::class],
        'HasOneThrough' => [HasOneThrough::class],
        'MorphOne' => [MorphOne::class],
        'MorphTo' => [MorphTo::class],
    ]);
});

describe('calculated classification', function () {
    it('treats any relationship as valid for calculated columns', function (string $relationshipType) {
        expect(
            relationshipValidatorFor($relationshipType)
                ->validateForClassification('whatever', 'App\\Models\\User', ColumnClassification::CALCULATED)
        )->toBeTrue();
    })->with([
        'BelongsTo' => [BelongsTo::class],
        'HasMany' => [HasMany::class],
        'MorphToMany' => [MorphToMany::class],
    ]);
});

describe('simple classification', function () {
    it('accepts to-one relationships as simple', function (string $relationshipType) {
        expect(
            relationshipValidatorFor($relationshipType)
                ->validateForClassification('tenant', 'App\\Models\\User', ColumnClassification::SIMPLE)
        )->toBeTrue();
    })->with([
        'BelongsTo' => [BelongsTo::class],
        'HasOne' => [HasOne::class],
        'HasOneThrough' => [HasOneThrough::class],
        'MorphOne' => [MorphOne::class],
        'MorphTo' => [MorphTo::class],
    ]);

    it('rejects to-many relationships as simple', function (string $relationshipType) {
        expect(
            relationshipValidatorFor($relationshipType)
                ->validateForClassification('roles', 'App\\Models\\User', ColumnClassification::SIMPLE)
        )->toBeFalse();
    })->with([
        'HasMany' => [HasMany::class],
        'HasManyThrough' => [HasManyThrough::class],
        'BelongsToMany' => [BelongsToMany::class],
        'MorphMany' => [MorphMany::class],
        'MorphToMany' => [MorphToMany::class],
    ]);

    it('accepts nested terminal to-many relationships as simple list columns', function () {
        expect(
            (new RelationshipValidator(new ModelService))
                ->validateForClassification('user.posts', Order::class, ColumnClassification::SIMPLE)
        )->toBeTrue();
    });

    it('accepts nested paths that traverse through a to-many parent as simple list columns', function () {
        expect(
            (new RelationshipValidator(new ModelService))
                ->validateForClassification('posts.user', User::class, ColumnClassification::SIMPLE)
        )->toBeTrue();
    });

    it('rejects nested paths containing an unresolvable segment', function () {
        expect(
            (new RelationshipValidator(new ModelService))
                ->validateForClassification('posts.missing', User::class, ColumnClassification::SIMPLE)
        )->toBeFalse();
    });
});

describe('relation subclasses without an alias', function () {
    it('accepts an aggregate column over a to-many relation subclass', function () {
        expect(
            (new RelationshipValidator(new ModelService))
                ->validateForClassification('users', SubclassedRelationModel::class, ColumnClassification::AGGREGATE)
        )->toBeTrue();
    });

    it('rejects an aggregate column over a to-one relation subclass', function () {
        expect(
            (new RelationshipValidator(new ModelService))
                ->validateForClassification('creator', SubclassedRelationModel::class, ColumnClassification::AGGREGATE)
        )->toBeFalse();
    });

    it('keeps the simple verdict for relation subclasses', function (string $relationship) {
        expect(
            (new RelationshipValidator(new ModelService))
                ->validateForClassification($relationship, SubclassedRelationModel::class, ColumnClassification::SIMPLE)
        )->toBeTrue();
    })->with(['creator', 'users']);
});
