<?php

declare(strict_types=1);

use Filament\Tables\Table;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;

require_once __DIR__ . '/../Support/custom-dashboards-plugin-stubs.php';

it('sorts custom dashboard report tables by a base model column', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $report = CustomReport::factory()->create([
        'creator_id' => $user->id,
        'data_model' => User::class,
        'columns' => [
            [
                'field' => 'code',
                'label' => 'Country Code',
                'type' => ColumnType::TEXT->value,
                'relationship' => 'country',
            ],
        ],
    ]);

    $widget = app(DataLensReportTableWidget::class);
    $widget->reportId = $report->id;

    $table = $widget->table(Table::make($widget));

    expect($table->getDefaultSortColumn())->toBe('id');
});
