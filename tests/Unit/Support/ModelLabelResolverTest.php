<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Cache;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Resources\AcronymLabelResource;
use Padmission\DataLens\Tests\Fixtures\Resources\LabeledModelResource;
use Padmission\DataLens\Tests\Fixtures\Resources\LowercaseLabelResource;
use Padmission\DataLens\Tests\Fixtures\Resources\OrderResource;

describe('ModelLabelResolver', function () {
    beforeEach(function () {
        Cache::flush();
        CacheManager::clear();
    });

    it('returns getModelLabel from a matching Filament resource', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([LabeledModelResource::class]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        $result = ModelLabelResolver::singular(Order::class);

        expect($result)->toBe('Translated Customer');
    });

    it('returns getPluralModelLabel from a matching Filament resource', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([LabeledModelResource::class]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        $result = ModelLabelResolver::plural(Order::class);

        expect($result)->toBe('Translated Customers');
    });

    it('title-cases an all-lowercase resource label', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([LowercaseLabelResource::class]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        expect(ModelLabelResolver::singular(Order::class))->toBe('Property Manager')
            ->and(ModelLabelResolver::plural(Order::class))->toBe('Property Managers');
    });

    it('preserves a resource label that already carries intentional casing', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([AcronymLabelResource::class]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        expect(ModelLabelResolver::singular(Order::class))->toBe('HOA')
            ->and(ModelLabelResolver::plural(Order::class))->toBe('HOAs');
    });

    it('prefers the resource named after the model when several resources share it', function (array $resources) {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn($resources);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        expect(ModelLabelResolver::singular(Order::class))->toBe('Order')
            ->and(ModelLabelResolver::plural(Order::class))->toBe('Orders');
    })->with([
        'workflow resource registered first' => [[LabeledModelResource::class, OrderResource::class]],
        'model resource registered first' => [[OrderResource::class, LabeledModelResource::class]],
    ]);

    it('uses the first matching resource when none is named after the model', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([LabeledModelResource::class, LowercaseLabelResource::class]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        expect(ModelLabelResolver::singular(Order::class))->toBe('Translated Customer');
    });

    it('falls back to snake-title humanization when no resource matches', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        $result = ModelLabelResolver::singular('App\\Models\\OrderItem');

        expect($result)->toBe('Order Item');
    });

    it('pluralizes the fallback singular via Str::plural', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        $result = ModelLabelResolver::plural('App\\Models\\OrderItem');

        expect($result)->toBe('Order Items');
    });

    it('appends subdirectory to fallback singular', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->andReturn([]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        $result = ModelLabelResolver::singular('App\\Models\\Shop\\Product');

        expect($result)->toBe('Product (Shop)');
    });

    it('caches results per panel and class', function () {
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('getResources')->once()->andReturn([LabeledModelResource::class]);
        $panel->shouldReceive('getId')->andReturn('admin');

        Filament::shouldReceive('getCurrentPanel')->andReturn($panel);

        $first = ModelLabelResolver::singular(Order::class);
        $second = ModelLabelResolver::singular(Order::class);

        expect($first)->toBe('Translated Customer');
        expect($second)->toBe('Translated Customer');
    });

    it('does not cache when no panel context is available', function () {
        Filament::shouldReceive('getCurrentPanel')->andReturn(null);
        Filament::shouldReceive('getDefaultPanel')->andThrow(new Exception('no default panel'));

        $first = ModelLabelResolver::singular('App\\Models\\OrderItem');
        $second = ModelLabelResolver::singular('App\\Models\\OrderItem');

        expect($first)->toBe('Order Item');
        expect($second)->toBe('Order Item');
    });
});
