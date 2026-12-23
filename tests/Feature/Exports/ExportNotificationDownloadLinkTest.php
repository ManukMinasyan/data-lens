<?php

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Jobs\MergeExportPartsJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

// Mirrors a host admin panel that saves its reports under a host tenant and
// reads them across tenants: no tenant is bound while such a report exports.
class CrossTenantAdminExportContext extends ExportContext
{
    public static ?string $hostTenantId = null;

    protected function bindReportTenant(CustomReport $report): void
    {
        if ((string) $report->getAttribute(Utils::getTenantKeyName()) !== self::$hostTenantId) {
            parent::bindReportTenant($report);

            return;
        }

        Context::forget(config('data-lens.tenant_context.key', 'tenant_id'));
    }
}

// A host policy decides who may read a report outside their own tenant.
class CrossTenantAdminReportPolicy
{
    public function view(User $user, CustomReport $report): bool
    {
        return (string) $report->creator_id === (string) $user->getKey();
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    config([
        'data-lens.storage_disk' => 'local',
        'data-lens.tenant_aware' => true,
        'data-lens.tenant_context.allow_without_tenant' => fn (): bool => true,
        'queue.default' => 'sync',
    ]);

    $this->hostTenant = Tenant::create(['name' => 'Host']);
    $this->organization = Tenant::create(['name' => 'Organization']);
    $this->otherOrganization = Tenant::create(['name' => 'Other organization']);

    CrossTenantAdminExportContext::$hostTenantId = (string) $this->hostTenant->id;
    app()->bind(ExportContext::class, CrossTenantAdminExportContext::class);
    Gate::policy(CustomReport::class, CrossTenantAdminReportPolicy::class);

    $this->requester = auth()->user();
    $this->requester->forceFill(['tenant_id' => $this->organization->id])->save();
});

afterEach(function (): void {
    CrossTenantAdminExportContext::$hostTenantId = null;
    TenantResolver::setOverrideTenantId(null);
    Context::forget('tenant_id');
});

function mergedExportDownloadUrl(User $requester, Tenant $reportTenant, string $filePath): string
{
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $requester->id,
        'data_model' => Order::class,
        'columns' => [['field' => 'status', 'label' => 'Status', 'type' => ColumnType::TEXT->value]],
    ]);
    $report->forceFill(['tenant_id' => $reportTenant->id])->save();

    $ids = Order::factory()->count(2)->create(['tenant_id' => $reportTenant->id])->sortBy('id')->pluck('id')->values()->all();

    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'user_type' => $requester->getMorphClass(),
        'user_id' => $requester->getKey(),
        'tenant_key' => (string) $reportTenant->id,
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => $filePath,
    ]);

    // Queue workers start with no tenant and no session.
    Context::forget('tenant_id');
    auth()->forgetGuards();

    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));
    (new MergeExportPartsJob($export, 1))->handle();

    expect($export->fresh()->status)->toBe(ExportStatus::Completed);

    $notification = DatabaseNotification::query()
        ->where('notifiable_type', $requester->getMorphClass())
        ->where('notifiable_id', $requester->getKey())
        ->sole();

    return $notification->data['actions'][0]['url'];
}

// The host's tenant middleware resolves the signed-in user's own organization.
function downloadExportAs(User $user, string $url, int | string | null $activeTenantId = null): TestResponse
{
    Context::add('tenant_id', (string) ($activeTenantId ?? $user->tenant_id));

    try {
        return test()->actingAs($user)->get($url);
    } finally {
        Context::forget('tenant_id');
    }
}

it('sends a cross-tenant admin export a link the same admin can download from their own organization', function (): void {
    $url = mergedExportDownloadUrl($this->requester, $this->hostTenant, 'data-lens/exports/admin/report.csv');

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($query['user'])->toBe((string) $this->requester->id)
        ->and($query)->not->toHaveKey('tenant');

    downloadExportAs($this->requester, $url)->assertOk();
});

it('refuses a cross-tenant admin export link to another user and to another organization\'s user', function (): void {
    $url = mergedExportDownloadUrl($this->requester, $this->hostTenant, 'data-lens/exports/admin/report.csv');
    $colleague = User::factory()->create(['tenant_id' => $this->organization->id]);
    $outsider = User::factory()->create(['tenant_id' => $this->otherOrganization->id]);

    downloadExportAs($this->requester, $url)->assertOk();
    downloadExportAs($colleague, $url)->assertForbidden();
    downloadExportAs($outsider, $url)->assertForbidden();
    $this->get($url)->assertForbidden();
});

it('keeps a tenant export link bound to the report\'s tenant', function (): void {
    $url = mergedExportDownloadUrl($this->requester, $this->organization, 'data-lens/exports/tenant/report.csv');
    $outsider = User::factory()->create(['tenant_id' => $this->otherOrganization->id]);

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($query['user'])->toBe((string) $this->requester->id)
        ->and($query['tenant'])->toBe((string) $this->organization->id);

    downloadExportAs($this->requester, $url)->assertOk();
    downloadExportAs($this->requester, $url, $this->otherOrganization->id)->assertForbidden();
    downloadExportAs($outsider, $url)->assertForbidden();
});
