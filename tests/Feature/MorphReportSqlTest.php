<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Database\Factories\PayableFactory;
use Padmission\DataLens\Tests\Database\Factories\PayableTargetAFactory;
use Padmission\DataLens\Tests\Database\Factories\PayableTargetBFactory;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;

beforeEach(function (): void {
    $targetA = (new PayableTargetAFactory)->create(['name' => 'Acme Co', 'email' => 'a@x.test']);
    $targetB = (new PayableTargetBFactory)->create(['name' => 'Bob Builder', 'website' => 'https://bob.test']);

    (new PayableFactory)->create([
        'payeeable_type' => PayableTargetA::class,
        'payeeable_id' => $targetA->id,
        'amount' => 100,
    ]);
    (new PayableFactory)->create([
        'payeeable_type' => PayableTargetB::class,
        'payeeable_id' => $targetB->id,
        'amount' => 200,
    ]);
});

// Helper: simulate the ReportDataService's behavior — eager-load morph relations,
// then traverse the encoded path per row. Mirrors how the data flows in the
// real report pipeline (sans Filament column rendering).
function morphTraverse(Payable $row, string $path): mixed
{
    $current = $row;
    foreach (RelationshipPathSegment::decodedPath($path) as [$relation, $morphTarget]) {
        if ($current === null) {
            return null;
        }

        if ($morphTarget !== null) {
            $storedType = $current->getAttribute("{$relation}_type");
            if ($storedType !== $morphTarget) {
                $morphMap = Relation::morphMap();
                $alias = array_flip($morphMap)[$morphTarget] ?? null;
                if ($alias === null || $storedType !== $alias) {
                    return null;
                }
            }
        }

        $current = $current?->{$relation};
    }

    return $current;
}

it('eager-loads the bare morph relation when the relationship has an @ encoding', function (): void {
    $bare = RelationshipPathSegment::relationOnlyPath('payeeable@' . PayableTargetA::class);

    expect($bare)->toBe('payeeable');

    // Confirm Eloquent can eager-load the bare name without error
    $rows = Payable::query()->with($bare)->get();
    expect($rows)->toHaveCount(2);
});

it('returns the target name only for rows whose payeeable_type matches branch A', function (): void {
    $rows = Payable::query()->with('payeeable')->get();
    $path = 'payeeable@' . PayableTargetA::class . '.name';

    $names = $rows->map(static fn ($row) => morphTraverse($row, $path))->all();

    expect($names)->toContain('Acme Co');
    expect(array_filter($names, static fn ($n) => $n === null))->toHaveCount(1);
});

it('returns the target name only for rows whose payeeable_type matches branch B', function (): void {
    $rows = Payable::query()->with('payeeable')->get();
    $path = 'payeeable@' . PayableTargetB::class . '.name';

    $names = $rows->map(static fn ($row) => morphTraverse($row, $path))->all();

    expect($names)->toContain('Bob Builder');
    expect(array_filter($names, static fn ($n) => $n === null))->toHaveCount(1);
});

it('produces per-row branch-specific values when both branches are projected', function (): void {
    $rows = Payable::query()->with('payeeable')->get();
    $pathA = 'payeeable@' . PayableTargetA::class . '.name';
    $pathB = 'payeeable@' . PayableTargetB::class . '.name';

    $combined = $rows->map(static fn ($row) => [
        'a' => morphTraverse($row, $pathA),
        'b' => morphTraverse($row, $pathB),
    ])->all();

    $acmeRow = collect($combined)->first(static fn ($r) => $r['a'] === 'Acme Co');
    $bobRow = collect($combined)->first(static fn ($r) => $r['b'] === 'Bob Builder');

    expect($acmeRow['b'])->toBeNull();
    expect($bobRow['a'])->toBeNull();
});

it('returns NULL when accessing a field that does not exist on the other branch', function (): void {
    // PayableTargetA has 'email', PayableTargetB doesn't.
    $rows = Payable::query()->with('payeeable')->get();
    $emailPath = 'payeeable@' . PayableTargetA::class . '.email';

    $emails = $rows->map(static fn ($row) => morphTraverse($row, $emailPath))->all();

    expect($emails)->toContain('a@x.test');
    expect(array_filter($emails, static fn ($e) => $e === null))->toHaveCount(1);
});

it('returns NULL when accessing PayableTargetB-only field on a PayableTargetA row', function (): void {
    $rows = Payable::query()->with('payeeable')->get();
    $websitePath = 'payeeable@' . PayableTargetB::class . '.website';

    $sites = $rows->map(static fn ($row) => morphTraverse($row, $websitePath))->all();

    expect($sites)->toContain('https://bob.test');
    expect(array_filter($sites, static fn ($s) => $s === null))->toHaveCount(1);
});
