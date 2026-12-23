<?php

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Padmission\DataLens\Services\ModelInfo\Relations\RelationFinder;
use Padmission\DataLens\Tests\Fixtures\Models\ConditionalRelationModel;
use Padmission\DataLens\Tests\Fixtures\Models\Relations\ActiveUsersHasMany;
use Padmission\DataLens\Tests\Fixtures\Models\Relations\CreatedBy;
use Padmission\DataLens\Tests\Fixtures\Models\SubclassedRelationModel;
use Padmission\DataLens\Tests\Fixtures\Models\UnionTypedRelationModel;

describe('RelationFinder', function () {
    test('skips relation-typed methods that return null', function () {
        $relations = RelationFinder::forModel(ConditionalRelationModel::class);

        expect($relations->pluck('name'))->toContain('user');
        expect($relations->pluck('name')->contains('inactiveOwner'))->toBeFalse();
        expect($relations->values()->all())->not->toContain(null);
    });

    test('uses the resolved relation type for union-typed relationship methods', function () {
        $relations = RelationFinder::forModel(UnionTypedRelationModel::class);

        expect($relations->pluck('name'))->toContain('user')
            ->and($relations->firstWhere('name', 'user')->type)->toBe(BelongsTo::class);
    });

    test('reports a relation subclass as the type it is aliased to', function () {
        config(['data-lens.relationship_type_aliases' => [ActiveUsersHasMany::class => HasMany::class]]);

        $relations = RelationFinder::forModel(SubclassedRelationModel::class);

        expect($relations->firstWhere('name', 'users')->type)->toBe(HasMany::class);
    });

    test('ignores an alias to a type the relation does not extend', function () {
        config(['data-lens.relationship_type_aliases' => [CreatedBy::class => HasMany::class]]);

        $relations = RelationFinder::forModel(SubclassedRelationModel::class);

        expect($relations->firstWhere('name', 'creator')->type)->toBe(CreatedBy::class);
    });

    test('reports a relation subclass without an alias as its own class', function () {
        $relations = RelationFinder::forModel(SubclassedRelationModel::class);

        expect($relations->firstWhere('name', 'users')->type)->toBe(ActiveUsersHasMany::class);
    });
});
