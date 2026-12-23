<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Spatie\SimpleExcel\SimpleExcelReader;

function writeExportToTempCsv(CustomReportExport $export): array
{
    $tempPath = sys_get_temp_dir() . '/' . uniqid('data_lens_export_', true) . '.csv';

    try {
        app(StreamingExportWriter::class)->write($export, $tempPath);

        return iterator_to_array(
            SimpleExcelReader::create($tempPath)->noHeaderRow()->getRows(),
            false
        );
    } finally {
        if (file_exists($tempPath)) {
            unlink($tempPath);
        }
    }
}

describe('StreamingExportWriter CSV formula injection', function () {
    test('escapes a formula-like column heading and still escapes formula-like data cells', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'status',
                    'label' => '=1+1',
                    'type' => ColumnType::TEXT->value,
                ],
                [
                    'field' => 'total',
                    'label' => 'Total',
                    'type' => ColumnType::NUMBER->value,
                ],
            ],
        ]);

        $user = User::factory()->create();
        Order::factory()->create([
            'user_id' => $user->id,
            'total' => 150.00,
            'status' => '=2+2',
        ]);

        $rows = writeExportToTempCsv(new CustomReportExport($report));

        expect($rows)->toHaveCount(2)
            ->and($rows[0][0])->toBe("'=1+1")
            ->and($rows[0][1])->toBe('Total')
            ->and($rows[1][0])->toBe("'=2+2");
    });

    test('escapes a formula-like export alias used as the heading', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'status',
                    'label' => 'Status',
                    'type' => ColumnType::TEXT->value,
                    'alias' => [
                        'alias' => '=HYPERLINK("http://evil.test","click")',
                        'use_for_exports' => true,
                        'use_for_schedules' => false,
                    ],
                ],
            ],
        ]);

        $user = User::factory()->create();
        Order::factory()->create([
            'user_id' => $user->id,
            'status' => 'completed',
        ]);

        $rows = writeExportToTempCsv(new CustomReportExport($report));

        expect($rows[0][0])->toBe("'=HYPERLINK(\"http://evil.test\",\"click\")")
            ->and($rows[1][0])->toBe('completed');
    });
});
