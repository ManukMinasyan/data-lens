<?php

use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

function resetDataLensConfiguration(): void
{
    // Reset to defaults
    DataLens::useCustomReportModel('Padmission\DataLens\Models\CustomReport');
    DataLens::useCustomReportUserModel('Padmission\DataLens\Models\CustomReportUser');
    DataLens::useCustomReportScheduleModel('Padmission\DataLens\Models\CustomReportSchedule');
    DataLens::useCustomReportScheduleRecipientModel('Padmission\DataLens\Models\CustomReportScheduleRecipient');
    DataLens::useCustomReportScheduleHistoryModel('Padmission\DataLens\Models\CustomReportScheduleHistory');

    // Reset tenant model to null using reflection since the method doesn't accept null
    $reflection = new ReflectionClass(DataLens::class);
    $property = $reflection->getProperty('tenantModel');
    $property->setAccessible(true);
    $property->setValue(null, null);

    // Reset timezone resolver to null
    $timezoneProperty = $reflection->getProperty('timezoneResolver');
    $timezoneProperty->setAccessible(true);
    $timezoneProperty->setValue(null, null);

    // Reset currency resolver to null
    $currencyProperty = $reflection->getProperty('currencyResolver');
    $currencyProperty->setAccessible(true);
    $currencyProperty->setValue(null, null);
}

describe('DataLens Configuration', function () {
    beforeEach(fn () => resetDataLensConfiguration());

    // The settings are static, so leave them as found for the next test file.
    afterEach(fn () => resetDataLensConfiguration());

    test('can get and set custom report model', function () {
        expect(DataLens::customReportModel())->toBe('Padmission\DataLens\Models\CustomReport');

        DataLens::useCustomReportModel('App\Models\MyCustomReport');
        expect(DataLens::customReportModel())->toBe('App\Models\MyCustomReport');
        DataLens::useCustomReportModel('Padmission\DataLens\Models\CustomReport');
    });

    test('can create new instance of custom report model', function () {
        $instance = DataLens::newCustomReportModel();
        expect($instance)->toBeInstanceOf(CustomReport::class);
    });

    test('can get and set custom report user model', function () {
        expect(DataLens::customReportUserModel())->toBe('Padmission\DataLens\Models\CustomReportUser');

        DataLens::useCustomReportUserModel('App\Models\MyCustomReportUser');
        expect(DataLens::customReportUserModel())->toBe('App\Models\MyCustomReportUser');
        DataLens::useCustomReportUserModel('Padmission\DataLens\Models\CustomReportUser');
    });

    test('can get and set custom report schedule model', function () {
        expect(DataLens::customReportScheduleModel())->toBe('Padmission\DataLens\Models\CustomReportSchedule');

        DataLens::useCustomReportScheduleModel('App\Models\MySchedule');
        expect(DataLens::customReportScheduleModel())->toBe('App\Models\MySchedule');
        DataLens::useCustomReportScheduleModel('Padmission\DataLens\Models\CustomReportSchedule'); // Reset to default
    });

    test('can get and set custom report schedule recipient model', function () {
        expect(DataLens::customReportScheduleRecipientModel())->toBe('Padmission\DataLens\Models\CustomReportScheduleRecipient');

        DataLens::useCustomReportScheduleRecipientModel('App\Models\MyRecipient');
        expect(DataLens::customReportScheduleRecipientModel())->toBe('App\Models\MyRecipient');
        DataLens::useCustomReportScheduleRecipientModel('Padmission\DataLens\Models\CustomReportScheduleRecipient');
    });

    test('can get and set custom report schedule history model', function () {
        expect(DataLens::customReportScheduleHistoryModel())->toBe('Padmission\DataLens\Models\CustomReportScheduleHistory');

        DataLens::useCustomReportScheduleHistoryModel('App\Models\MyHistory');
        expect(DataLens::customReportScheduleHistoryModel())->toBe('App\Models\MyHistory');
        DataLens::useCustomReportScheduleHistoryModel('Padmission\DataLens\Models\CustomReportScheduleHistory');
    });

    test('tenant model defaults to null', function () {
        expect(DataLens::tenantModel())->toBeNull();
    });

    test('can set and get tenant model', function () {
        DataLens::useTenantModel('App\Models\Tenant');
        expect(DataLens::tenantModel())->toBe('App\Models\Tenant');
    });

    test('throws exception when creating new tenant model instance without setting model', function () {
        expect(fn () => DataLens::newTenantModel())
            ->toThrow(Exception::class, 'Tenant model is not set.');
    });

    test('can create new tenant model instance when model is set', function () {
        DataLens::useTenantModel(User::class);
        $instance = DataLens::newTenantModel();
        expect($instance)->toBeInstanceOf(User::class);
    });

    test('can configure table using callback', function () {
        $callback = fn ($table) => $table->searchable();
        DataLens::configureTableUsing($callback);

        expect(DataLens::configureTable())->toBe($callback);
    });

    test('can set and get timezone resolver', function () {
        $resolver = fn () => 'America/New_York';
        DataLens::setTimezoneResolver($resolver);

        expect(DataLens::getTimezoneResolver())->toBe($resolver);
    });

    test('getTimezone calls resolver when set', function () {
        $resolver = fn () => 'Europe/London';
        DataLens::setTimezoneResolver($resolver);

        expect(DataLens::getTimezone())->toBe('Europe/London');
    });

    test('getTimezone returns config default when no resolver set', function () {
        config(['data-lens.timezone.default' => 'UTC']);
        expect(DataLens::getTimezone())->toBe('UTC');
    });

    test('can set and get currency resolver', function () {
        $resolver = fn () => 'EUR';
        DataLens::setCurrencyResolver($resolver);

        expect(DataLens::getCurrencyResolver())->toBe($resolver);
    });

    test('getCurrency calls resolver when set', function () {
        DataLens::setCurrencyResolver(fn () => 'GBP');

        expect(DataLens::getCurrency())->toBe('GBP');
    });

    test('getCurrency returns config default when no resolver set', function () {
        config(['data-lens.currency.default' => 'CAD']);
        expect(DataLens::getCurrency())->toBe('CAD');
    });

    test('newCustomReportExport lowercases the format for custom exporters', function () {
        $report = CustomReport::factory()->createSimple();
        $export = DataLens::newCustomReportExport($report, 'CSV');
        $format = (new ReflectionProperty($export, 'format'))->getValue($export);

        expect($format)->toBe('csv');
    });
});
