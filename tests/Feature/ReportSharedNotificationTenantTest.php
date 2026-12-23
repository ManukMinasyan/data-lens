<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Config;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Notifications\ReportSharedNotification;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function (): void {
    $this->creator = User::factory()->create();
    $this->sharedUser = User::factory()->create();
});

function registerTenantPanel(string $id, string $path): void
{
    $panel = Panel::make()
        ->id($id)
        ->path($path)
        ->tenant(Tenant::class)
        ->plugin(DataLensPlugin::make());

    app(PanelRegistry::class)->register($panel);
}

describe('ReportSharedNotification without tenancy', function () {
    test('toDatabase generates url pointing to the report', function () {
        $report = CustomReport::factory()->create(['creator_id' => $this->creator->id]);

        $notification = new ReportSharedNotification($report, $this->creator);
        $data = $notification->toDatabase($this->sharedUser);

        expect($data['url'])->toBeString()
            ->and($data['url'])->toContain('custom-reports')
            ->and($data['url'])->toContain((string) $report->getKey());
    });

    test('toMail builds without throwing', function () {
        $report = CustomReport::factory()->create(['creator_id' => $this->creator->id]);

        $notification = new ReportSharedNotification($report, $this->creator);
        $mail = $notification->toMail($this->sharedUser);

        expect($mail)->toBeInstanceOf(MailMessage::class);
    });

    test('toDatabase includes correct report metadata', function () {
        $report = CustomReport::factory()->create([
            'creator_id' => $this->creator->id,
            'name' => 'Sales Overview',
        ]);

        $notification = new ReportSharedNotification($report, $this->creator);
        $data = $notification->toDatabase($this->sharedUser);

        expect($data)
            ->toHaveKey('report_id', $report->id)
            ->toHaveKey('report_name', 'Sales Overview')
            ->toHaveKey('shared_by', $this->creator->name)
            ->toHaveKey('shared_by_id', $this->creator->id)
            ->toHaveKey('url');
    });

    test('resolveTenant returns null when no tenancy is configured', function () {
        $report = CustomReport::factory()->create(['creator_id' => $this->creator->id]);

        $notification = new ReportSharedNotification($report, $this->creator);

        $method = new ReflectionMethod($notification, 'resolveTenant');

        expect($method->invoke($notification))->toBeNull();
    });
});

describe('ReportSharedNotification with Filament panel tenancy', function () {
    beforeEach(function (): void {
        Config::set('data-lens.column_names.tenant_foreign_key', 'tenant_id');

        $this->tenant = Tenant::create(['name' => 'Test Tenant']);

        registerTenantPanel('tenant-notify-test', 'tenant-notify-test');
        Filament::setCurrentPanel('tenant-notify-test');
        Filament::setTenant($this->tenant);
    });

    afterEach(function (): void {
        Filament::setCurrentPanel('admin');
    });

    test('resolveTenant returns tenant model from report attribute when panel has tenancy', function () {
        $report = CustomReport::factory()->create([
            'creator_id' => $this->creator->id,
            'tenant_id' => $this->tenant->id,
        ]);

        $notification = new ReportSharedNotification($report, $this->creator);

        $method = new ReflectionMethod($notification, 'resolveTenant');
        $result = $method->invoke($notification);

        expect($result)->toBeInstanceOf(Model::class)
            ->and($result->getKey())->toBe($this->tenant->getKey());
    });

    test('resolveTenant returns null when report has no tenant_id', function () {
        $report = CustomReport::factory()->create([
            'creator_id' => $this->creator->id,
            'tenant_id' => null,
        ]);

        $notification = new ReportSharedNotification($report, $this->creator);

        $method = new ReflectionMethod($notification, 'resolveTenant');

        expect($method->invoke($notification))->toBeNull();
    });

    test('resolveTenant resolves tenant in queue context without active Filament tenant', function () {
        $report = CustomReport::factory()->create([
            'creator_id' => $this->creator->id,
            'tenant_id' => $this->tenant->id,
        ]);

        // Simulate queue context: no active Filament tenant
        Filament::setTenant(null);

        $notification = new ReportSharedNotification($report, $this->creator);

        $method = new ReflectionMethod($notification, 'resolveTenant');
        $result = $method->invoke($notification);

        expect($result)->toBeInstanceOf(Model::class)
            ->and($result->getKey())->toBe($this->tenant->getKey());
    });

});

describe('ReportSharedNotification with tenant_aware and panel tenancy', function () {
    beforeEach(function (): void {
        Config::set('data-lens.tenant_aware', true);
        Config::set('data-lens.column_names.tenant_foreign_key', 'tenant_id');

        $this->tenant = Tenant::create(['name' => 'Full Tenant']);

        registerTenantPanel('full-tenant-test', 'full-tenant-test');

        // Register the tenant relationship (normally done at ServiceProvider boot)
        CustomReport::resolveRelationUsing(
            'tenant',
            fn (CustomReport $report) => $report->belongsTo(Tenant::class, 'tenant_id')
        );

        Filament::setCurrentPanel('full-tenant-test');
        Filament::setTenant($this->tenant);
    });

    afterEach(function (): void {
        Config::set('data-lens.tenant_aware', false);
        Filament::setCurrentPanel('admin');
    });

    test('resolveTenant uses relationship when tenant_aware is enabled', function () {
        $report = CustomReport::factory()->create([
            'creator_id' => $this->creator->id,
            'tenant_id' => $this->tenant->id,
        ]);

        $notification = new ReportSharedNotification($report, $this->creator);

        $method = new ReflectionMethod($notification, 'resolveTenant');
        $result = $method->invoke($notification);

        expect($result)->toBeInstanceOf(Tenant::class)
            ->and($result->getKey())->toBe($this->tenant->getKey());
    });

    test('resolveTenant uses relationship in queue context without active Filament tenant', function () {
        $report = CustomReport::factory()->create([
            'creator_id' => $this->creator->id,
            'tenant_id' => $this->tenant->id,
        ]);

        Filament::setTenant(null);

        $notification = new ReportSharedNotification($report, $this->creator);

        $method = new ReflectionMethod($notification, 'resolveTenant');
        $result = $method->invoke($notification);

        expect($result)->toBeInstanceOf(Tenant::class)
            ->and($result->getKey())->toBe($this->tenant->getKey());
    });
});

describe('ReportSharedNotification notification channels', function () {
    test('includes both database and mail channels by default', function () {
        $report = CustomReport::factory()->create(['creator_id' => $this->creator->id]);
        $notification = new ReportSharedNotification($report, $this->creator);

        expect($notification->via($this->sharedUser))->toBe(['database', 'mail']);
    });

    test('excludes database channel when disabled', function () {
        Config::set('data-lens.features.sharing.notifications.database', false);

        $report = CustomReport::factory()->create(['creator_id' => $this->creator->id]);
        $notification = new ReportSharedNotification($report, $this->creator);

        expect($notification->via($this->sharedUser))->toBe(['mail']);
    });

    test('excludes mail channel when disabled', function () {
        Config::set('data-lens.features.sharing.notifications.email', false);

        $report = CustomReport::factory()->create(['creator_id' => $this->creator->id]);
        $notification = new ReportSharedNotification($report, $this->creator);

        expect($notification->via($this->sharedUser))->toBe(['database']);
    });
});
