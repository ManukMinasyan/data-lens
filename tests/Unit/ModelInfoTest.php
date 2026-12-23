<?php

use Padmission\DataLens\Services\ModelInfo\ModelInfo;
use Padmission\DataLens\Tests\Fixtures\Models\Post;

describe('ModelInfo', function () {
    test('preserves connection name when not null', function () {
        $modelInfo = ModelInfo::forModel(Post::class);

        expect($modelInfo->connectionName)->not->toBeNull()
            ->and($modelInfo->connectionName)->toBeString();
    });

    test('creates ModelInfo from class string', function () {
        $modelInfo = ModelInfo::forModel(Post::class);

        expect($modelInfo)->toBeInstanceOf(ModelInfo::class)
            ->and($modelInfo->class)->toBe(Post::class);
    });

    test('creates ModelInfo from model instance', function () {
        $post = Post::factory()->create();
        $modelInfo = ModelInfo::forModel($post);

        expect($modelInfo)->toBeInstanceOf(ModelInfo::class)
            ->and($modelInfo->class)->toBe(Post::class);
    });
});
