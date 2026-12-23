<?php

declare(strict_types=1);

use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;

it('returns the declared targets for a model that uses the trait', function (): void {
    expect(MorphTargetResolver::targetsFor(Payable::class, 'payeeable'))
        ->toBe([PayableTargetA::class, PayableTargetB::class]);
});

it('returns an empty array for an undeclared relation', function (): void {
    expect(MorphTargetResolver::targetsFor(Payable::class, 'somethingElse'))->toBe([]);
});

it('returns an empty array for a model that does not use the trait', function (): void {
    expect(MorphTargetResolver::targetsFor(Order::class, 'payeeable'))->toBe([]);
});

it('reports isSupported true only when the relation is declared and is a MorphTo', function (): void {
    expect(MorphTargetResolver::isSupported(Payable::class, 'payeeable'))->toBeTrue();
    expect(MorphTargetResolver::isSupported(Payable::class, 'somethingElse'))->toBeFalse();
    expect(MorphTargetResolver::isSupported(Order::class, 'payeeable'))->toBeFalse();
});

it('builds option labels using ModelLabelResolver', function (): void {
    $options = MorphTargetResolver::optionsFor(Payable::class, 'payeeable');

    expect($options)->toHaveKeys([PayableTargetA::class, PayableTargetB::class]);
    expect($options[PayableTargetA::class])->toBeString()->not->toBe('');
    expect($options[PayableTargetB::class])->toBeString()->not->toBe('');
});

it('includes the MorphTo in getRelationships when the host uses the trait', function (): void {
    $relationships = ModelService::getRelationships(Payable::class, 'singular');

    expect(array_keys($relationships))->toContain('payeeable');
});

it('omits MorphTo relations on models that do not use the trait', function (): void {
    $relationships = ModelService::getRelationships(Order::class, 'singular');

    expect(array_keys($relationships))->not->toContain('payeeable');
});

it('returns synthetic fields for each declared MorphTo on a model', function (): void {
    $fields = MorphTargetResolver::syntheticFields(Payable::class);

    expect($fields)->toHaveKey('payeeable_type');
    expect($fields['payeeable_type']['label'])->toContain('payeeable');
    expect($fields['payeeable_type']['options'])->toBeArray()->not->toBeEmpty();
});

it('exposes the synthetic type field via ModelService::getModelFields as a flat label', function (): void {
    $fields = ModelService::getModelFields(Payable::class);

    expect(array_keys($fields))->toContain('payeeable_type');
    expect($fields['payeeable_type'])->toBeString();
});
