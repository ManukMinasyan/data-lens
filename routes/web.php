<?php

use Illuminate\Support\Facades\Route;
use Padmission\DataLens\Http\Controllers\ExportDownloadController;
use Padmission\DataLens\Http\Controllers\ReportDownloadController;

Route::name('data-lens.')->group(function () {
    Route::get('/exports/download/{path}', ExportDownloadController::class)
        ->middleware(['web', 'signed'])
        ->where('path', '.*')
        ->name('export.download');

    Route::get('/reports/download/{schedule}/{filename}', [ReportDownloadController::class, 'download'])
        ->name('report.download')
        ->middleware(['web', 'signed']);
});
