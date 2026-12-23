<?php

declare(strict_types=1);

use Padmission\DataLens\Filters\Table\Strategies\Aggregate\RelationshipResolver;
use Padmission\DataLens\Tests\Fixtures\Models\SubclassedRelationModel;

it('resolves a belongs-to subclass with no alias to its owner key', function (): void {
    expect((new RelationshipResolver)->getForeignKeyFromRelationship(new SubclassedRelationModel, 'creator'))->toBe('id');
});
