<?php

declare(strict_types=1);

use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;

it('round-trips encode -> decode for a single morph segment', function (): void {
    $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);
    [$relation, $morphTarget] = RelationshipPathSegment::decodeSegment($encoded);

    expect($relation)->toBe('payeeable');
    expect($morphTarget)->toBe(PayableTargetA::class);
});

it('round-trips encode -> decode for a morph segment plus nested relation', function (): void {
    $first = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);
    $second = RelationshipPathSegment::encodeSegment('users', null);
    $path = $first . '.' . $second;

    expect(RelationshipPathSegment::decodedPath($path))->toBe([
        ['payeeable', PayableTargetA::class],
        ['users', null],
    ]);
});

it('decodes a stored encoded relationship path into form level fields', function (): void {
    $column = [
        'relationship' => 'payeeable@' . PayableTargetA::class,
        'field' => 'name',
        'label' => 'Payee Name',
    ];

    $decoded = RelationshipPathSegment::decodeColumnRelationship($column);

    expect($decoded['first_level_relationship'])->toBe('payeeable');
    expect($decoded['first_level_morph_target'])->toBe(PayableTargetA::class);
});

it('decodes a column without a morph target into clean level fields', function (): void {
    $column = [
        'relationship' => 'user.profile',
        'field' => 'name',
    ];

    $decoded = RelationshipPathSegment::decodeColumnRelationship($column);

    expect($decoded['first_level_relationship'])->toBe('user');
    expect($decoded['first_level_morph_target'])->toBeNull();
    expect($decoded['second_level_relationship'])->toBe('profile');
    expect($decoded['second_level_morph_target'])->toBeNull();
});

it('preserves a column with no relationship key set', function (): void {
    $column = ['field' => 'amount', 'label' => 'Amount'];

    expect(RelationshipPathSegment::decodeColumnRelationship($column))->toBe($column);
});

it('preserves a column with an empty relationship', function (): void {
    $column = ['relationship' => '', 'field' => 'id'];

    expect(RelationshipPathSegment::decodeColumnRelationship($column))->toBe($column);
});

it('decodes a morph-followed-by-relation path into both levels', function (): void {
    $column = [
        'relationship' => 'payeeable@' . PayableTargetB::class . '.website',
        'field' => 'name',
    ];

    $decoded = RelationshipPathSegment::decodeColumnRelationship($column);

    expect($decoded['first_level_relationship'])->toBe('payeeable');
    expect($decoded['first_level_morph_target'])->toBe(PayableTargetB::class);
    expect($decoded['second_level_relationship'])->toBe('website');
    expect($decoded['second_level_morph_target'])->toBeNull();
});
