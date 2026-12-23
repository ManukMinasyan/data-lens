<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Jobs\NotifyExportCompleteJob;
use Padmission\DataLens\Livewire\ExportProgress;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

// A second auth model over the same ids, as an app with separate admin and
// user models has: the same id must not unlock the other model's exports.
class ExportLinkAdmin extends User
{
    protected $table = 'users';
}

class ExportLinkEmailIdentifiedUser extends User
{
    protected $table = 'users';

    public function getAuthIdentifierName(): string
    {
        return 'email';
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('data-lens.storage_disk', 'local');
});

function progressPanelDownloadLink(User $owner, ?string $reportTenant = null, ?string $activeTenant = null): string
{
    if ($reportTenant !== null) {
        config()->set([
            'data-lens.tenant_aware' => true,
            'data-lens.column_names.tenant_foreign_key' => 'panel_id',
            'data-lens.cache.tenant_resolver' => fn () => $activeTenant,
        ]);
    }

    $report = CustomReport::factory()->createSimple([
        'creator_id' => $owner->id,
        'panel_id' => $reportTenant,
    ]);
    $path = 'data-lens/exports/' . $owner->id . '/2026-12/report-' . $report->id . '.csv';
    Storage::disk('local')->put($path, "a,b\n1,2\n");

    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $owner->getMorphClass(),
        'user_id' => $owner->id,
        'tenant_key' => $reportTenant,
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'file_path' => $path,
        'total_rows' => 1,
        'processed_rows' => 1,
    ]);

    test()->actingAs($owner);

    $html = Livewire::test(ExportProgress::class, ['report' => $report])
        ->assertSee('Download')
        ->html();

    preg_match('/<a href="([^"]+)"[^>]*>\s*Download/', $html, $matches);
    expect($matches)->toHaveKey(1);

    return html_entity_decode($matches[1]);
}

/** @return array<string, string> */
function downloadLinkQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

function useActiveTenant(?string $tenantId): void
{
    config()->set('data-lens.cache.tenant_resolver', fn () => $tenantId);
}

it('binds the progress panel link to its owner and lets the owner download it', function (?string $reportTenant, ?string $activeTenant, ?string $expectedTenant): void {
    $owner = makeTestUser();

    $link = progressPanelDownloadLink($owner, $reportTenant, $activeTenant);
    $query = downloadLinkQuery($link);

    expect($query['user'] ?? null)->toBe((string) $owner->id)
        ->and($query['user_type'] ?? null)->toBe($owner->getMorphClass())
        ->and($query['tenant'] ?? null)->toBe($expectedTenant);

    $this->actingAs($owner)->get($link)->assertOk();
})->with([
    'tenancy off, tenant null' => [null, null, null],
    'tenant export' => ['7', '7', '7'],
    'cross-tenant admin export, tenant 0' => ['0', '0', '0'],
]);

it('refuses a forwarded progress panel link', function (string $who): void {
    $owner = makeTestUser();
    $link = progressPanelDownloadLink($owner, '7', '7');

    match ($who) {
        'a different user in the same tenant' => $this->actingAs(makeTestUser()),
        'a user in another tenant' => [$this->actingAs(makeTestUser()), useActiveTenant('8')],
        'the owner, from another tenant' => useActiveTenant('8'),
        'a guest' => auth()->logout(),
    };

    $this->get($link)->assertForbidden();
})->with([
    'a different user in the same tenant',
    'a user in another tenant',
    'the owner, from another tenant',
    'a guest',
]);

it('refuses a forwarded cross-tenant admin export link', function (?string $tenant): void {
    $admin = makeTestUser();
    $link = progressPanelDownloadLink($admin, $tenant, $tenant);

    $this->actingAs(makeTestUser())->get($link)->assertForbidden();

    auth()->logout();
    $this->get($link)->assertForbidden();
})->with([
    'tenancy off, tenant null' => [null],
    'tenant 0' => ['0'],
]);

it('refuses another auth model that has the exporter\'s id', function (string $issuer): void {
    $owner = makeTestUser();

    if ($issuer === 'progress panel') {
        $link = progressPanelDownloadLink($owner);
    } else {
        $path = 'data-lens/exports/' . $owner->id . '/2026-12/notified.csv';
        Storage::disk('local')->put($path, "a,b\n1,2\n");
        $link = (fn (): string => $this->createSignedDownloadUrl())->call(new NotifyExportCompleteJob($owner, $path, 'csv'));
    }

    $this->actingAs(ExportLinkAdmin::query()->findOrFail($owner->id))->get($link)->assertForbidden();
    $this->actingAs($owner)->get($link)->assertOk();
})->with(['progress panel', 'notification']);

it('refuses a signed export link that names no user type', function (): void {
    $owner = makeTestUser();
    $path = 'data-lens/exports/' . $owner->id . '/2026-12/untyped.csv';
    Storage::disk('local')->put($path, "a,b\n1,2\n");

    $untyped = URL::temporarySignedRoute('data-lens.export.download', now()->addDays(7), [
        'path' => $path,
        'user' => (string) $owner->id,
    ]);

    $this->actingAs($owner)->get($untyped)->assertForbidden();
});

it('lets a user whose auth identifier is not its key download its own progress link', function (): void {
    $owner = ExportLinkEmailIdentifiedUser::query()->findOrFail(makeTestUser()->id);

    $link = progressPanelDownloadLink($owner);

    expect(downloadLinkQuery($link)['user'] ?? null)->toBe($owner->email);
    $this->actingAs($owner)->get($link)->assertOk();
});

it('lets a user whose auth identifier is not its key download its own notification link', function (): void {
    $owner = ExportLinkEmailIdentifiedUser::query()->findOrFail(makeTestUser()->id);
    $path = 'data-lens/exports/' . $owner->id . '/2026-12/notified.csv';
    Storage::disk('local')->put($path, "a,b\n1,2\n");

    $link = (fn (): string => $this->createSignedDownloadUrl())->call(new NotifyExportCompleteJob($owner, $path, 'csv'));

    $this->actingAs($owner)->get($link)->assertOk();
});

it('renders no download link when the export\'s user no longer resolves', function (): void {
    $owner = makeTestUser();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $owner->getMorphClass(),
        'user_id' => $owner->id,
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'file_path' => 'data-lens/exports/' . $owner->id . '/2026-12/orphan.csv',
        'total_rows' => 1,
        'processed_rows' => 1,
    ]);
    $this->actingAs($owner);
    $owner->delete();

    Livewire::test(ExportProgress::class, ['report' => $report])
        ->assertSee('CSV')
        ->assertDontSee('Download');
});

it('refuses a signed export link that is not bound to a user', function (): void {
    $owner = makeTestUser();
    $path = 'data-lens/exports/' . $owner->id . '/2026-12/unbound.csv';
    Storage::disk('local')->put($path, "a,b\n1,2\n");

    $unbound = URL::temporarySignedRoute('data-lens.export.download', now()->addDays(7), ['path' => $path]);

    $this->actingAs($owner)->get($unbound)->assertForbidden();

    auth()->logout();
    $this->get($unbound)->assertForbidden();
});

it('still lets the owner download from the export-complete notification link', function (?string $tenant): void {
    $owner = makeTestUser();
    $path = 'data-lens/exports/' . $owner->id . '/2026-12/notified.csv';
    Storage::disk('local')->put($path, "a,b\n1,2\n");

    if ($tenant !== null) {
        config()->set(['data-lens.tenant_aware' => true, 'data-lens.column_names.tenant_foreign_key' => 'panel_id']);
        useActiveTenant($tenant);
    }

    $job = new NotifyExportCompleteJob($owner, $path, 'csv');
    $link = (fn (): string => $this->createSignedDownloadUrl())->call($job);

    $this->actingAs($owner)->get($link)->assertOk();
    $this->actingAs(makeTestUser())->get($link)->assertForbidden();
})->with([
    'tenancy off' => [null],
    'tenant export' => ['7'],
    'cross-tenant admin export' => ['0'],
]);

it('lets the owner download when signed in on a panel guard other than the default', function (): void {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
    Filament::getPanel('test')->authGuard('admin');

    try {
        $owner = makeTestUser();
        $link = progressPanelDownloadLink($owner);

        // Signed in on the panel's guard only: nobody on `web`.
        auth()->guard('web')->logout();
        $this->actingAs($owner, 'admin');
        // actingAs() also makes `admin` the default guard; the download route runs under `web`.
        auth()->shouldUse('web');

        $this->get($link)->assertOk();

        // The same link stays bound: another user on the admin guard is refused.
        $this->actingAs(makeTestUser(), 'admin');
        auth()->shouldUse('web');
        $this->get($link)->assertForbidden();
    } finally {
        Filament::getPanel('test')->authGuard('web');
    }
});
