<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Schemas\Components\Utilities\Get;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Filters\TableRepeater\Inputs\TextInputBuilder;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 2));
    Filament::setCurrentPanel(Filament::getPanel('test'));
    DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);
});

it('searches text suggestions while typing beyond the initial result limit', function (): void {
    foreach (range(1, 20) as $index) {
        User::factory()->create(['name' => sprintf('Alpha %02d', $index)]);
    }

    User::factory()->create(['name' => 'City Alliance TLS']);

    $get = Mockery::mock(Get::class);
    $get->shouldReceive('__invoke')->andReturnUsing(fn (string $key): mixed => match ($key) {
        'field' => 'name',
        'operator' => TextCondition::EQUALS->value,
        'text_value' => 'City Alliance',
        default => null,
    });

    $input = (new TextInputBuilder)->build(User::class);
    $datalistOptions = invade($input)->datalistOptions;
    $suggestions = $datalistOptions($get);

    expect($input->isLiveDebounced())->toBeTrue()
        ->and($input->getLiveDebounce())->toBe(300)
        ->and($suggestions)->toContain('City Alliance TLS');
});

it('suggests nothing for a model the host excluded, even when the client submits it', function (): void {
    User::factory()->create(['name' => 'Hidden Person']);
    config()->set('data-lens.excluded_models', [User::class]);

    $get = Mockery::mock(Get::class);
    $get->shouldReceive('__invoke')->andReturnUsing(fn (string $key): mixed => match ($key) {
        'field' => 'name',
        'operator' => TextCondition::EQUALS->value,
        'text_value' => 'Hidden',
        default => null,
    });

    $input = (new TextInputBuilder)->build(User::class);
    $datalistOptions = invade($input)->datalistOptions;

    expect($datalistOptions($get))->toBe([]);
});
