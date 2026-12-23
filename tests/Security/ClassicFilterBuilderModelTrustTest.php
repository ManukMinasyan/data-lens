<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Schemas\Components\Utilities\Get;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Filters\TableRepeater\Inputs\SelectInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\TableRepeaterFilterBuilder;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\EnumStatusOrder;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 2));
    Filament::setCurrentPanel(Filament::getPanel('test'));
    DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);
});

it('trusts only a model the report builder offers', function (): void {
    expect(TableRepeaterFilterBuilder::trustedModel(User::class))->toBe(User::class)
        ->and(TableRepeaterFilterBuilder::trustedModel(CustomReport::class))->toBeNull()
        ->and(TableRepeaterFilterBuilder::trustedModel('App\\Nope'))->toBeNull()
        ->and(TableRepeaterFilterBuilder::trustedModel(['x']))->toBeNull();

    config()->set('data-lens.excluded_models', [User::class]);

    expect(TableRepeaterFilterBuilder::trustedModel(User::class))->toBeNull();
});

it('gives no select options for an untrusted data_model sent from the browser', function (): void {
    $optionsFor = function (string $dataModel): array {
        $get = Mockery::mock(Get::class);
        $get->shouldReceive('__invoke')->andReturnUsing(fn (string $key): mixed => match ($key) {
            'field' => 'status',
            '../../../../../../data_model' => $dataModel,
            default => null,
        });

        return (invade((new SelectInputBuilder)->build())->options)($get);
    };

    expect($optionsFor(EnumStatusOrder::class))->not->toBe([])
        ->and($optionsFor(CustomReport::class))->toBe([]);

    config()->set('data-lens.excluded_models', [EnumStatusOrder::class]);

    expect($optionsFor(EnumStatusOrder::class))->toBe([]);
});
