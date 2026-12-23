<?php

use Padmission\DataLens\DataLensPlugin;

test('default model directory is app/Models', function () {
    $plugin = DataLensPlugin::make();

    expect($plugin->getModelDirectories())->toBe([app_path('Models')]);
});

test('can configure single model directory', function () {
    $plugin = DataLensPlugin::make()
        ->modelDirectories(['domain/Models']);

    expect($plugin->getModelDirectories())->toBe(['domain/Models']);
});

test('can configure multiple model directories', function () {
    $plugin = DataLensPlugin::make()
        ->modelDirectories(['app/Models', 'domain/Models', 'src/Domain']);

    expect($plugin->getModelDirectories())->toBe(['app/Models', 'domain/Models', 'src/Domain']);
});

test('merges multiple calls to model directories', function () {
    $plugin = DataLensPlugin::make()
        ->modelDirectories(['app/Models'])
        ->modelDirectories(['domain/Models'])
        ->modelDirectories(['src/Domain']);

    expect($plugin->getModelDirectories())->toBe(['app/Models', 'domain/Models', 'src/Domain']);
});

test('removes duplicate directories', function () {
    $plugin = DataLensPlugin::make()
        ->modelDirectories(['app/Models', 'domain/Models'])
        ->modelDirectories(['domain/Models', 'src/Domain']);

    expect($plugin->getModelDirectories())->toBe(['app/Models', 'domain/Models', 'src/Domain']);
});

test('throws exception for empty directory path', function () {
    expect(fn () => DataLensPlugin::make()->modelDirectories(['']))
        ->toThrow(InvalidArgumentException::class, 'Model directory path cannot be empty.');
});

test('throws exception for directory traversal', function () {
    expect(fn () => DataLensPlugin::make()->modelDirectories(['../../../etc']))
        ->toThrow(InvalidArgumentException::class, "Model directory path cannot contain '..' for security reasons");
});

test('each plugin instance maintains its own configuration', function () {
    $plugin1 = DataLensPlugin::make()->modelDirectories(['app/Models']);
    $plugin2 = DataLensPlugin::make()->modelDirectories(['domain/CustomerModels']);

    // Each plugin instance should maintain its own configuration
    expect($plugin1->getModelDirectories())
        ->toBe(['app/Models'])
        ->and($plugin2->getModelDirectories())
        ->toBe(['domain/CustomerModels']);
});
