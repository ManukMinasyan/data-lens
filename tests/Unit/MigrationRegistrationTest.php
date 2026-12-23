<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;

/**
 * Guards against the 3.3.0 regression where a migration shipped in
 * database/migrations/ was never registered, so it could neither be published
 * nor run while the model already wrote to its column.
 *
 * The package uses discoversMigrations(), so the publish group must contain
 * every file in the migrations directory — no hand-maintained list to forget.
 */
test('every migration file on disk is publishable under the data-lens-migrations tag', function () {
    $published = collect(ServiceProvider::pathsToPublish(null, 'data-lens-migrations'))
        ->keys()
        ->map(fn (string $path): string => basename($path))
        ->filter(fn (string $name): bool => str_ends_with($name, '.php'))
        ->sort()
        ->values()
        ->all();

    $onDisk = collect(File::files(__DIR__ . '/../../database/migrations'))
        ->map(fn ($file): string => $file->getFilename())
        ->sort()
        ->values()
        ->all();

    expect($onDisk)->not->toBeEmpty()
        ->and($published)->toBe($onDisk);
});
