<?php

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\File;
use Padmission\DataLens\Support\MigrationPublisher;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * Upgrading Data Lens must not need a manual publish step: migrations an app
 * does not have yet are copied in after package:discover (composer install and
 * update) and before migrate.
 */

$packageMigrations = dirname(__DIR__, 2) . '/database/migrations';

$packageNames = fn (): array => collect(File::files($packageMigrations))
    ->map(fn ($file): string => $file->getFilenameWithoutExtension())
    ->sort()
    ->values()
    ->all();

$publishAs = function (string $directory, array $names): void {
    foreach ($names as $index => $name) {
        File::put(sprintf('%s/2025_01_01_%06d_%s.php', $directory, $index, $name), '<?php');
    }
};

beforeEach(function () use ($packageMigrations): void {
    $this->appMigrations = sys_get_temp_dir() . '/data-lens-migrations-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->appMigrations);

    $this->publisher = new MigrationPublisher($packageMigrations, $this->appMigrations);
    $this->app->instance(MigrationPublisher::class, $this->publisher);
});

afterEach(function (): void {
    File::deleteDirectory($this->appMigrations);
});

test('nothing is published into an app that has not installed Data Lens', function () {
    expect($this->publisher->isInstalled())->toBeFalse()
        ->and($this->publisher->publishMissing())->toBe([])
        ->and(File::files($this->appMigrations))->toBeEmpty();
});

test('migrations added since the last publish are copied in, once', function () use ($packageNames, $publishAs, $packageMigrations) {
    $names = $packageNames();
    $publishAs($this->appMigrations, array_slice($names, 0, 6));

    $published = $this->publisher->publishMissing();

    expect($published)->toHaveCount(count($names) - 6);

    foreach (array_slice($names, 6) as $index => $name) {
        expect($published[$index])->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_' . preg_quote($name, '/') . '\.php$/')
            ->and(File::get("{$this->appMigrations}/{$published[$index]}"))->toBe(File::get("{$packageMigrations}/{$name}.php"));
    }

    // Published in run order: each later migration sorts after the one before it.
    $sorted = $published;
    sort($sorted);

    expect($sorted)->toBe($published)
        ->and($this->publisher->missing())->toBe([])
        ->and($this->publisher->publishMissing())->toBe([]);
});

test('migrations published under an earlier release\'s name are not published again', function () use ($packageNames, $publishAs) {
    $publishAs($this->appMigrations, [
        'create_custom_reports_table',
        '002_create_custom_report_summaries_table',
        '07_add_tenant_share_announced_at_to_custom_reports_table',
        '07_create_data_lens_exports_table',
    ]);

    $missing = $this->publisher->missing();

    expect($missing)
        ->not->toContain('01_create_custom_reports_table')
        ->not->toContain('02_create_custom_report_summaries_table')
        ->not->toContain('10_add_tenant_share_announced_at_to_custom_reports_table')
        ->not->toContain('11_create_data_lens_exports_table')
        ->toContain('03_create_data_lens_cd_configurations_table')
        ->and(count($missing))->toBe(count($packageNames()) - 4);
});

test('a failed copy keeps the migrations already published and leaves no partial file', function () use ($packageNames, $publishAs, $packageMigrations) {
    $names = $packageNames();
    $source = sys_get_temp_dir() . '/data-lens-source-' . bin2hex(random_bytes(6));
    File::copyDirectory($packageMigrations, $source);
    chmod("{$source}/{$names[3]}.php", 0);
    $publishAs($this->appMigrations, [$names[0]]);

    try {
        $published = (new MigrationPublisher($source, $this->appMigrations))->publishMissing();
    } finally {
        chmod("{$source}/{$names[3]}.php", 0644);
        File::deleteDirectory($source);
    }

    expect($published)->toHaveCount(2)
        ->and($published[0])->toEndWith("_{$names[1]}.php")
        ->and($published[1])->toEndWith("_{$names[2]}.php")
        ->and(collect(File::allFiles($this->appMigrations))->map->getFilename()->filter(fn (string $file): bool => ! str_ends_with($file, '.php'))->all())->toBe([])
        ->and($this->publisher->missing()[0])->toBe($names[3]);
});

test('package:discover publishes missing migrations and says so', function () use ($publishAs) {
    $publishAs($this->appMigrations, ['01_create_custom_reports_table']);
    $output = new BufferedOutput;

    event(new CommandFinished('package:discover', new ArrayInput([]), $output, 0));

    expect($this->publisher->missing())->toBe([])
        ->and($output->fetch())->toContain('Data Lens: published migration database/migrations/');
});

test('migrate publishes missing migrations before it runs', function () use ($publishAs) {
    $publishAs($this->appMigrations, ['01_create_custom_reports_table']);

    event(new CommandStarting('migrate', new ArrayInput([]), new BufferedOutput));

    expect($this->publisher->missing())->toBe([]);
});

test('other commands do not publish', function () use ($publishAs) {
    $publishAs($this->appMigrations, ['01_create_custom_reports_table']);

    event(new CommandFinished('list', new ArrayInput([]), new BufferedOutput, 0));
    event(new CommandStarting('db:seed', new ArrayInput([]), new BufferedOutput));

    expect($this->publisher->missing())->not->toBe([]);
});

test('auto publishing can be turned off', function () use ($publishAs) {
    config()->set('data-lens.migrations.auto_publish', false);
    $publishAs($this->appMigrations, ['01_create_custom_reports_table']);

    event(new CommandFinished('package:discover', new ArrayInput([]), new BufferedOutput, 0));

    expect($this->publisher->missing())->not->toBe([]);
});

test('every migration can run again on a migrated database', function () use ($packageMigrations) {
    foreach (File::files($packageMigrations) as $file) {
        $migration = require $file->getPathname();

        expect(fn () => $migration->up())->not->toThrow(Throwable::class);
    }
});
