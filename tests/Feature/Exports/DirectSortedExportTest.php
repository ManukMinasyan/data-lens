<?php

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DirectDescendingExport extends CustomReportExport
{
    public function query(): Builder
    {
        return parent::query()->orderBy('orders.id', 'desc');
    }
}

it('ignores explicit report ordering in direct downloads', function () {
    $report = CustomReport::factory()->createSimple([
        'data_model' => Order::class,
        'columns' => [['field' => 'id', 'label' => 'Id', 'type' => ColumnType::NUMBER->value]],
    ]);
    $ids = Order::factory()->count(3)->create()->pluck('id')->sort()->values()->map(strval(...))->all();
    DataLens::useCustomReportExportClass(DirectDescendingExport::class);

    $manager = new class extends ResultsRelationManager
    {
        public function download(CustomReport $report): StreamedResponse
        {
            return $this->directExport($report, 'csv', 'sorted.csv');
        }
    };

    try {
        ob_start();
        ($manager->download($report)->getCallback())();
        $contents = ob_get_clean();
        $lines = explode("\n", trim(ltrim($contents, "\xEF\xBB\xBF")));

        expect(array_map('trim', array_slice($lines, 1)))->toBe($ids);
    } finally {
        DataLens::useCustomReportExportClass(CustomReportExport::class);
    }
});
