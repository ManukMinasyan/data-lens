<?php

declare(strict_types=1);

namespace Padmission\DataLens\Http\Controllers\Api;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Http\Requests\ReportDataRequest;
use Padmission\DataLens\Http\Resources\ReportResource;
use Padmission\DataLens\Services\ReportDataService;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportDataService $reportDataService
    ) {}

    public function show(string $uuid): ReportResource
    {
        $report = DataLens::newCustomReportModel()::where('api_uuid', $uuid)
            ->where('settings->api->enabled', true)
            ->where('is_draft', false)
            ->firstOrFail();

        return new ReportResource($report);
    }

    public function data(ReportDataRequest $request, string $uuid): LengthAwarePaginator
    {
        $report = DataLens::newCustomReportModel()::where('api_uuid', $uuid)
            ->where('settings->api->enabled', true)
            ->where('is_draft', false)
            ->firstOrFail();

        $validated = $request->validated();

        try {
            return $this->reportDataService->getData(
                $report,
                $validated['page'],
                $validated['per_page']
            );
        } catch (InvalidReportDefinition $exception) {
            abort(422, $exception->getMessage());
        }
    }
}
