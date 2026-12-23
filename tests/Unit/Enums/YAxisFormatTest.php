<?php

declare(strict_types=1);

use Padmission\DataLens\Data\Widgets\WidgetConfigurationData;
use Padmission\DataLens\Enums\YAxisFormat;

test('the chart script formats every y-axis format', function (YAxisFormat $format): void {
    $script = file_get_contents(__DIR__ . '/../../../resources/js/data-lens-chart-plugin.js');

    expect($script)->toContain("case '{$format->value}':");
})->with(YAxisFormat::cases());

test('every y-axis format has default decimals when decimals are left on auto', function (YAxisFormat $format, int $decimals): void {
    $config = new WidgetConfigurationData(yAxisFormat: $format->value);

    expect($config->getYAxisDecimalPlaces())->toBe($decimals);
})->with([
    [YAxisFormat::NUMBER, 0],
    [YAxisFormat::NUMBER_THOUSANDS, 0],
    [YAxisFormat::NUMBER_MILLIONS, 1],
    [YAxisFormat::MONEY_FULL, 2],
    [YAxisFormat::MONEY_THOUSANDS, 0],
    [YAxisFormat::MONEY_MILLIONS, 1],
    [YAxisFormat::PERCENTAGE, 1],
]);
