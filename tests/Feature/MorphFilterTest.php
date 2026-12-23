<?php

declare(strict_types=1);

use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Data\Filters\RelationshipExpressionContent;
use Padmission\DataLens\Filters\Table\Strategies\RelationshipFilterStrategy;
use Padmission\DataLens\Tests\Database\Factories\PayableFactory;
use Padmission\DataLens\Tests\Database\Factories\PayableTargetAFactory;
use Padmission\DataLens\Tests\Database\Factories\PayableTargetBFactory;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;

beforeEach(function (): void {
    $this->aWithName = (new PayableTargetAFactory)->create(['name' => 'Acme']);
    $this->aNullName = (new PayableTargetAFactory)->create(['name' => null]);
    $this->bNullName = (new PayableTargetBFactory)->create(['name' => null]);

    $this->paymentA1 = (new PayableFactory)->create([
        'payeeable_type' => PayableTargetA::class,
        'payeeable_id' => $this->aWithName->id,
    ]);
    $this->paymentA2 = (new PayableFactory)->create([
        'payeeable_type' => PayableTargetA::class,
        'payeeable_id' => $this->aNullName->id,
    ]);
    $this->paymentB1 = (new PayableFactory)->create([
        'payeeable_type' => PayableTargetB::class,
        'payeeable_id' => $this->bNullName->id,
    ]);
});

it('whereHasMorph with type constraint matches only the chosen branch', function (): void {
    // Mirrors the auto-injected type predicate from Q4 β:
    // a filter on "payeeable@TargetA.name = Acme" should match only TargetA-typed rows.
    $matching = Payable::query()
        ->whereHasMorph('payeeable', [PayableTargetA::class], function ($q): void {
            $q->where('name', 'Acme');
        })
        ->get();

    expect($matching->pluck('id')->all())->toBe([$this->paymentA1->id]);
});

it('whereHasMorph with type + IS NULL excludes other-branch rows', function (): void {
    // The footgun-prevention case: "TargetA.name IS NULL" should NOT match TargetB rows.
    $matching = Payable::query()
        ->whereHasMorph('payeeable', [PayableTargetA::class], function ($q): void {
            $q->whereNull('name');
        })
        ->get();

    expect($matching->pluck('id')->all())->toBe([$this->paymentA2->id]);
});

it('filter by payeeable_type (synthetic field) returns only that branch', function (): void {
    // Mirrors Q4 γ — filter directly on the morph type column.
    $matching = Payable::query()
        ->where('payeeable_type', PayableTargetA::class)
        ->get();

    expect($matching->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->paymentA1->id, $this->paymentA2->id])->sort()->values()->all());
});

it('the compiled RelationshipFilterStrategy routes morph filters through whereHasMorph', function (): void {
    $filter = new RelationshipExpression(
        type: 'RelationshipExpression',
        data: RelationshipExpressionContent::from([
            'relationship' => 'payeeable@' . PayableTargetA::class,
            'condition_type' => 'has',
            'fields' => [],
        ]),
    );

    $strategy = new RelationshipFilterStrategy;
    $query = Payable::query();
    $strategy->apply($query, $filter, Payable::class);

    $sql = $query->toSql();
    expect($sql)->toContain('payeeable_type');
});
