<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Padmission\DataLens\Filters\TableRepeater\FilterGroupRepeater;
use Padmission\DataLens\Filters\TableRepeater\TableRepeaterFilterBuilder;

dataset('missing repeater item', [
    'item key absent' => [[]],
    'item key explicitly null' => [['item' => null]],
]);

describe('TableRepeaterFilterBuilder handles missing item argument', function () {

    it('addFieldCondition action early returns when item context is absent', function (array $arguments) {
        $closure = getActionClosureFromBuilder('buildAddFieldConditionAction');
        $mock = Mockery::mock(FilterGroupRepeater::class);
        $mock->shouldNotReceive('getState');
        $mock->shouldNotReceive('state');

        $result = $closure(
            ['type' => 'field_expression', 'field' => 'name', 'operator' => '=', 'value' => 'test'],
            $arguments,
            $mock,
        );

        expect($result)->toBeNull();
    })->with('missing repeater item');

    it('addRelationshipCondition action early returns when item context is absent', function (array $arguments) {
        $closure = getActionClosureFromBuilder('buildAddRelationshipConditionAction');
        $mock = Mockery::mock(FilterGroupRepeater::class);
        $mock->shouldNotReceive('getState');
        $mock->shouldNotReceive('state');

        $result = $closure(
            ['type' => 'relationship_expression'],
            $arguments,
            $mock,
        );

        expect($result)->toBeNull();
    })->with('missing repeater item');

    it('addAggregateCondition action early returns when item context is absent', function (array $arguments) {
        $closure = getActionClosureFromBuilder('buildAddAggregateConditionAction');
        $mock = Mockery::mock(FilterGroupRepeater::class);
        $mock->shouldNotReceive('getState');
        $mock->shouldNotReceive('state');

        $result = $closure(
            ['type' => 'aggregate_expression'],
            $arguments,
            $mock,
        );

        expect($result)->toBeNull();
    })->with('missing repeater item');

    it('toggleLogicOperator action early returns when item context is absent', function (array $arguments) {
        $closure = getActionClosureFromBuilder('buildLogicOperatorToggleAction');
        $mock = Mockery::mock(FilterGroupRepeater::class);
        $mock->shouldNotReceive('getState');
        $mock->shouldNotReceive('state');

        $result = $closure($arguments, $mock);

        expect($result)->toBeNull();
    })->with('missing repeater item');

    it('toggleLogicOperator label returns match_all default when item context is absent', function (array $arguments) {
        $action = invokeProtectedMethod(new TableRepeaterFilterBuilder, 'buildLogicOperatorToggleAction');
        $mock = Mockery::mock(FilterGroupRepeater::class);

        $labelClosure = extractPropertyClosure($action, 'label');
        $result = $labelClosure($arguments, $mock);

        expect($result)->toBe(__('data-lens::data-lens.filters.match_all'));
    })->with('missing repeater item');

    it('toggleLogicOperator color returns info default when item context is absent', function (array $arguments) {
        $action = invokeProtectedMethod(new TableRepeaterFilterBuilder, 'buildLogicOperatorToggleAction');
        $mock = Mockery::mock(FilterGroupRepeater::class);

        $colorClosure = extractPropertyClosure($action, 'color');
        $result = $colorClosure($arguments, $mock);

        expect($result)->toBe('info');
    })->with('missing repeater item');

    it('toggleLogicOperator tooltip returns match_any default when item context is absent', function (array $arguments) {
        $action = invokeProtectedMethod(new TableRepeaterFilterBuilder, 'buildLogicOperatorToggleAction');
        $mock = Mockery::mock(FilterGroupRepeater::class);

        $tooltipClosure = extractPropertyClosure($action, 'tooltip');
        $result = $tooltipClosure($arguments, $mock);

        expect($result)->toBe(__('data-lens::data-lens.filters.click_to_match_any'));
    })->with('missing repeater item');
});

describe('FilterGroupRepeater hydration preserves UUID key assignment', function () {

    test('FilterGroupRepeater overrides setUp to handle data transformation', function () {
        $reflection = new ReflectionMethod(FilterGroupRepeater::class, 'setUp');

        expect($reflection->getDeclaringClass()->getName())
            ->toBe(FilterGroupRepeater::class);
    });

    test('buildFilterGroupsRepeater does not externally override afterStateHydrated', function () {
        $reflection = new ReflectionClass(TableRepeaterFilterBuilder::class);

        expect($reflection->hasMethod('handleStateHydration'))->toBeFalse();
    });
});

function getActionClosureFromBuilder(string $method): Closure
{
    $action = invokeProtectedMethod(new TableRepeaterFilterBuilder, $method);

    return $action->getActionFunction();
}

function invokeProtectedMethod(object $object, string $method, array $args = []): mixed
{
    $reflection = new ReflectionMethod($object, $method);

    return $reflection->invoke($object, ...$args);
}

function extractPropertyClosure(Action $action, string $propertyName): mixed
{
    $reflection = new ReflectionObject($action);
    $property = $reflection->getProperty($propertyName);

    return $property->getValue($action);
}
