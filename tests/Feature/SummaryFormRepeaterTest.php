<?php

declare(strict_types=1);

use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Grid;
use Padmission\DataLens\Resources\CustomReportResource\Schemas\StatWidgetConfigurationForm;
use Padmission\DataLens\Resources\CustomReportResource\Schemas\SummaryForm;

function getPropertyValue($object, string $property): mixed
{
    $reflection = new ReflectionClass($object);

    while ($reflection && ! $reflection->hasProperty($property)) {
        $reflection = $reflection->getParentClass();
    }

    if (! $reflection) {
        throw new Exception("Property {$property} not found");
    }

    $reflectionProperty = $reflection->getProperty($property);
    $reflectionProperty->setAccessible(true);

    return $reflectionProperty->getValue($object);
}

describe('SummaryForm Repeater Structure', function () {
    test('widgets management section returns form repeater with proper configuration', function () {
        $component = SummaryForm::getWidgetsManagementSection(null);

        expect($component)->toBeInstanceOf(Repeater::class);

        // Check configuration directly without triggering evaluation
        $isCollapsible = getPropertyValue($component, 'isCollapsible');
        $isReorderable = getPropertyValue($component, 'isReorderable');
        $isCloneable = getPropertyValue($component, 'isCloneable');

        expect($isCollapsible)->toBeTrue()
            ->and($isReorderable)->toBeTrue()
            ->and($isCloneable)->toBeTrue();

        // Check schema structure - access the 'default' key which stores the main schema
        $childComponents = getPropertyValue($component, 'childComponents');
        expect($childComponents)->toBeArray()->toHaveKey('default');

        $defaultSchema = $childComponents['default'];
        expect($defaultSchema)->not->toBeEmpty();

        $firstChild = $defaultSchema[0];
        expect($firstChild)->toBeInstanceOf(Grid::class);
    });

    test('group by columns field uses form repeater with grid layout', function () {
        $component = SummaryForm::getGroupByColumnsField(['name' => 'Name'], null);

        expect($component)->toBeInstanceOf(Repeater::class);

        // Check configuration directly without triggering evaluation
        $isCollapsible = getPropertyValue($component, 'isCollapsible');
        $isReorderable = getPropertyValue($component, 'isReorderable');

        expect($isCollapsible)->toBeTrue()
            ->and($isReorderable)->toBeTrue();

        // Check schema structure
        $childComponents = getPropertyValue($component, 'childComponents');
        expect($childComponents)->toBeArray()->toHaveKey('default');

        $defaultSchema = $childComponents['default'];
        expect($defaultSchema)->toHaveCount(2)
            ->and($defaultSchema[0])->toBeInstanceOf(Grid::class);
    });

    test('aggregations field uses form repeater with grid layout', function () {
        $component = SummaryForm::getAggregationsField(['name' => 'Name'], false, null);

        expect($component)->toBeInstanceOf(Repeater::class);

        // Check configuration directly without triggering evaluation
        $isCollapsible = getPropertyValue($component, 'isCollapsible');
        $isReorderable = getPropertyValue($component, 'isReorderable');
        $isCloneable = getPropertyValue($component, 'isCloneable');

        expect($isCollapsible)->toBeTrue()
            ->and($isReorderable)->toBeTrue()
            ->and($isCloneable)->toBeTrue();

        // Check schema structure
        $childComponents = getPropertyValue($component, 'childComponents');
        expect($childComponents)->toBeArray()->toHaveKey('default');

        $defaultSchema = $childComponents['default'];
        expect($defaultSchema)->not->toBeEmpty()
            ->and($defaultSchema[1])->toBeInstanceOf(Grid::class)
            ->and($defaultSchema[2])->toBeInstanceOf(Grid::class);
    });

    test('stat widget configuration repeater uses form repeater with grids', function () {
        $component = StatWidgetConfigurationForm::getStatConfigurationRepeater(null);

        expect($component)->toBeInstanceOf(Repeater::class);

        // Check configuration directly without triggering evaluation
        $isCollapsible = getPropertyValue($component, 'isCollapsible');
        $isReorderable = getPropertyValue($component, 'isReorderable');
        $isCloneable = getPropertyValue($component, 'isCloneable');

        expect($isCollapsible)->toBeTrue()
            ->and($isReorderable)->toBeTrue()
            ->and($isCloneable)->toBeTrue();

        // Check schema structure
        $childComponents = getPropertyValue($component, 'childComponents');
        expect($childComponents)->toBeArray()->toHaveKey('default');

        $defaultSchema = $childComponents['default'];
        expect($defaultSchema)->not->toBeEmpty();

        $gridCount = 0;
        foreach ($defaultSchema as $child) {
            if ($child instanceof Grid) {
                $gridCount++;
            }
        }

        expect($gridCount)->toBeGreaterThanOrEqual(3);
    });

    test('all form repeaters no longer use table layout', function () {
        $widgetsComponent = SummaryForm::getWidgetsManagementSection(null);
        $groupByComponent = SummaryForm::getGroupByColumnsField(['name' => 'Name'], null);
        $aggregationsComponent = SummaryForm::getAggregationsField(['name' => 'Name'], false, null);
        $statsComponent = StatWidgetConfigurationForm::getStatConfigurationRepeater(null);

        foreach ([$widgetsComponent, $groupByComponent, $aggregationsComponent, $statsComponent] as $component) {
            expect($component)->toBeInstanceOf(Repeater::class);

            // Check schema structure without triggering evaluation
            $childComponents = getPropertyValue($component, 'childComponents');
            expect($childComponents)->toBeArray()->toHaveKey('default');

            $defaultSchema = $childComponents['default'];
            expect($defaultSchema)->not->toBeEmpty();

            $hasGridLayout = false;
            foreach ($defaultSchema as $child) {
                if ($child instanceof Grid) {
                    $hasGridLayout = true;

                    break;
                }
            }

            expect($hasGridLayout)->toBeTrue('Repeater should contain Grid components for layout, not table layout');
        }
    });
});
