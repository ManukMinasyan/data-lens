<?php

declare(strict_types=1);

use Padmission\DataLens\Support\RelationshipPathSegment;

it('encodes a plain segment unchanged when no morph target is given', function (): void {
    expect(RelationshipPathSegment::encodeSegment('users', null))->toBe('users');
    expect(RelationshipPathSegment::encodeSegment('users', ''))->toBe('users');
});

it('encodes a morph segment with the @ sigil', function (): void {
    expect(RelationshipPathSegment::encodeSegment('payeeable', 'App\\Models\\Agency'))
        ->toBe('payeeable@App\\Models\\Agency');
});

it('decodes a plain segment into (relation, null)', function (): void {
    expect(RelationshipPathSegment::decodeSegment('users'))->toBe(['users', null]);
});

it('decodes an encoded segment into (relation, morphTarget)', function (): void {
    expect(RelationshipPathSegment::decodeSegment('payeeable@App\\Models\\Agency'))
        ->toBe(['payeeable', 'App\\Models\\Agency']);
});

it('returns the bare relation name from any segment', function (): void {
    expect(RelationshipPathSegment::relation('users'))->toBe('users');
    expect(RelationshipPathSegment::relation('payeeable@App\\Models\\Agency'))->toBe('payeeable');
});

it('returns the morph target or null', function (): void {
    expect(RelationshipPathSegment::morphTarget('users'))->toBeNull();
    expect(RelationshipPathSegment::morphTarget('payeeable@App\\Models\\Agency'))->toBe('App\\Models\\Agency');
});

it('returns an empty array for null or empty path segments', function (): void {
    expect(RelationshipPathSegment::segments(null))->toBe([]);
    expect(RelationshipPathSegment::segments(''))->toBe([]);
});

it('splits a dotted path into raw segments preserving the sigil', function (): void {
    expect(RelationshipPathSegment::segments('payeeable@App\\Models\\Agency.users.country'))
        ->toBe(['payeeable@App\\Models\\Agency', 'users', 'country']);
});

it('decodes a full path into per-segment (relation, morphTarget) pairs', function (): void {
    expect(RelationshipPathSegment::decodedPath('payeeable@App\\Models\\Agency.users'))
        ->toBe([
            ['payeeable', 'App\\Models\\Agency'],
            ['users', null],
        ]);
});

it('strips morph encoding to produce a relation-only path', function (): void {
    expect(RelationshipPathSegment::relationOnlyPath('payeeable@App\\Models\\Agency.users.country'))
        ->toBe('payeeable.users.country');
    expect(RelationshipPathSegment::relationOnlyPath('users.profile'))->toBe('users.profile');
    expect(RelationshipPathSegment::relationOnlyPath(null))->toBe('');
});
