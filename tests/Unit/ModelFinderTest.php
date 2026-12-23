<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Padmission\DataLens\Services\ModelInfo\ModelFinder;

describe('ModelFinder', function () {
    test('returns a collection', function () {
        $models = ModelFinder::all();

        expect($models)->toBeInstanceOf(Collection::class);
    });

    test('handles non-existent directory gracefully', function () {
        $models = ModelFinder::all(__DIR__ . '/non-existent-directory');

        expect($models)
            ->toBeInstanceOf(Collection::class)
            ->toHaveCount(0);
    });

    test('excludes non-model classes', function () {
        $servicesPath = dirname(__DIR__, 2) . '/src/Services';
        $models = ModelFinder::all($servicesPath, dirname(__DIR__, 2));

        expect($models)
            ->toBeInstanceOf(Collection::class)
            ->toHaveCount(0);
    });

    test('handles empty directory', function () {
        $emptyDir = sys_get_temp_dir() . '/empty_' . uniqid();
        @mkdir($emptyDir);

        $models = ModelFinder::all($emptyDir);

        expect($models)
            ->toBeInstanceOf(Collection::class)
            ->toHaveCount(0);

        @rmdir($emptyDir);
    });

    test('handles directory with PHP files that are not classes', function () {
        $tempDir = sys_get_temp_dir() . '/test_' . uniqid();
        @mkdir($tempDir);
        file_put_contents($tempDir . '/helpers.php', '<?php function helper() { return "test"; }');

        $models = ModelFinder::all($tempDir);

        expect($models)
            ->toBeInstanceOf(Collection::class)
            ->toHaveCount(0);

        @unlink($tempDir . '/helpers.php');
        @rmdir($tempDir);
    });

    test('handles permission errors gracefully', function () {
        if (PHP_OS_FAMILY === 'Windows') {
            expect(true)->toBeTrue();

            return;
        }

        $restrictedDir = sys_get_temp_dir() . '/restricted_' . uniqid();
        @mkdir($restrictedDir, 0000);

        $models = ModelFinder::all($restrictedDir);

        expect($models)
            ->toBeInstanceOf(Collection::class)
            ->toHaveCount(0);

        @chmod($restrictedDir, 0777);
        @rmdir($restrictedDir);
    });
});

describe('ModelFinder with application context', function () {
    test('can find models from default app path when run within Laravel app', function () {
        $models = ModelFinder::all();

        expect($models)->toBeInstanceOf(Collection::class);

        if ($models->isNotEmpty()) {
            $models->each(function ($model) {
                expect(class_exists($model))->toBeTrue();
                expect(is_subclass_of($model, Model::class))->toBeTrue();
            });
        }
    });
});

describe('ModelFinder caching and performance', function () {
    test('maintains consistent results across multiple calls', function () {
        $dir = sys_get_temp_dir() . '/consistent_' . uniqid();
        @mkdir($dir);

        $models1 = ModelFinder::all($dir);
        $models2 = ModelFinder::all($dir);

        expect($models1->toArray())->toBe($models2->toArray());

        @rmdir($dir);
    });
});
