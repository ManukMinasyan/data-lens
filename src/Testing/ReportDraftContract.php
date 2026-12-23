<?php

declare(strict_types=1);

namespace Padmission\DataLens\Testing;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\Utils;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;

/*
 * Draft privacy is enforced inside Data Lens, but it runs against each host's
 * report model, tenancy and panel, so every host runs this against its own.
 */
final readonly class ReportDraftContract
{
    private function __construct(private ReportDraftHost $host) {}

    public static function run(ReportDraftHost $host): void
    {
        (new self($host))->register();
    }

    public static function assertReportModel(ReportDraftHost $host): void
    {
        Assert::assertSame(
            $host->reportModel(),
            DataLens::customReportModel(),
            sprintf('Data Lens builds reports on [%1$s], not the host model [%2$s]: call DataLens::useCustomReportModel(%2$s::class) in a service provider.', DataLens::customReportModel(), $host->reportModel()),
        );
    }

    public static function assertTenancy(ReportDraftHost $host): void
    {
        $tenantKey = $host->tenantKey();

        Assert::assertSame(
            $tenantKey !== null,
            Utils::isTenantEnabled(),
            $tenantKey === null
                ? 'Data Lens is tenant aware but the host declares no tenant key: return the tenant column from tenantKey().'
                : 'The host declares a tenant key but Data Lens is not tenant aware: set data-lens.tenant_aware to true.',
        );

        if ($tenantKey === null) {
            return;
        }

        Assert::assertSame(
            Utils::getTenantKeyName(),
            $tenantKey,
            sprintf('The host tenant key [%s] differs from the Data Lens tenant column [%s]: set data-lens.column_names.tenant_foreign_key.', $tenantKey, Utils::getTenantKeyName()),
        );
    }

    public static function assertDraftCreated(ReportDraftHost $host): void
    {
        $creator = $host->creator();
        $draft = self::createDraft($host, $creator);

        Assert::assertSame(
            $host->reportModel(),
            $draft::class,
            sprintf('createDraft built a [%s], not the host model [%s].', $draft::class, $host->reportModel()),
        );
        Assert::assertTrue((bool) $draft->getAttribute('is_draft'), 'The report createDraft built is not marked as a draft.');
        Assert::assertSame(
            (string) $creator->getKey(),
            (string) $draft->getAttribute('creator_id'),
            'The draft does not belong to the user who created it.',
        );

        $tenantKey = $host->tenantKey();

        if ($tenantKey === null) {
            return;
        }

        Assert::assertNotNull($host->currentTenantId(), 'currentTenantId() returns null on a host that declares a tenant key.');
        Assert::assertSame(
            (string) $host->currentTenantId(),
            (string) $draft->getAttribute($tenantKey),
            'The draft does not carry the current tenant.',
        );
    }

    public static function assertDraftIsNotFoundForColleague(ReportDraftHost $host): void
    {
        $creator = $host->creator();
        $colleague = $host->colleague();
        $draft = self::createDraft($host, $creator);

        self::signIn($host, $colleague);

        try {
            Livewire::test(self::viewPage($host), ['record' => $draft->getRouteKey()])->assertNotFound();
        } catch (ExpectationFailedException $exception) {
            throw new ExpectationFailedException("The view page does not answer 404 to a colleague opening the creator's draft: {$exception->getMessage()}", null, $exception);
        }
    }

    public static function assertSharedReportOpensForColleague(ReportDraftHost $host): void
    {
        $creator = $host->creator();
        $colleague = $host->colleague();
        $draft = self::createDraft($host, $creator);

        self::signIn($host, $creator);
        $published = app(ReportWriter::class)->publish($draft, $creator);
        $published->users()->attach($colleague->getKey());

        self::signIn($host, $colleague);

        try {
            Livewire::test(self::viewPage($host), ['record' => $published->getRouteKey()])->assertSuccessful();
        } catch (ExpectationFailedException $exception) {
            throw new ExpectationFailedException("The colleague cannot open a published report shared with them, so the host's view policy refuses them: {$exception->getMessage()}", null, $exception);
        }
    }

    private function register(): void
    {
        $host = $this->host;

        it('wires the host report model into Data Lens', function () use ($host): void {
            ReportDraftContract::assertReportModel($host);
        });

        it('wires Data Lens tenancy to the host tenant key', function () use ($host): void {
            ReportDraftContract::assertTenancy($host);
        });

        it('creates a draft on the host report model for its creator', function () use ($host): void {
            ReportDraftContract::assertDraftCreated($host);
        });

        it('answers 404 when a colleague opens a draft', function () use ($host): void {
            ReportDraftContract::assertDraftIsNotFoundForColleague($host);
        });

        it('opens a published report shared with a colleague', function () use ($host): void {
            ReportDraftContract::assertSharedReportOpensForColleague($host);
        });
    }

    private static function createDraft(ReportDraftHost $host, Model & Authenticatable $creator): CustomReport
    {
        self::signIn($host, $creator);

        return app(ReportWriter::class)->createDraft($creator, 'Contract draft', ReportDefinition::from([
            'data_model' => $host->dataModel() ?? $creator::class,
            'columns' => [
                ['field' => 'id', 'label' => 'ID', 'type' => 'text', 'classification' => 'simple', 'relationship' => null],
            ],
            'filter_groups' => [],
            'summaries' => [],
        ]))->report;
    }

    private static function signIn(ReportDraftHost $host, Authenticatable $user): void
    {
        self::usePanel($host);
        $host->actingAs($user);
    }

    private static function usePanel(ReportDraftHost $host): Panel
    {
        $id = $host->panelId();
        $panel = $id === null ? Filament::getDefaultPanel() : Filament::getPanel($id, isStrict: false);

        Assert::assertNotNull($panel, sprintf('No Filament panel with the id [%s] is registered.', $id));

        Filament::setCurrentPanel($panel);
        Filament::bootCurrentPanel();

        return $panel;
    }

    private static function viewPage(ReportDraftHost $host): string
    {
        $page = $host->viewPage();

        if ($page !== null) {
            return $page;
        }

        $panel = self::usePanel($host);
        $resource = $panel->getModelResource(DataLens::customReportModel());

        Assert::assertNotNull(
            $resource,
            sprintf('Panel [%s] registers no resource for the report model [%s]: register the Data Lens plugin on it, set panelId(), or return the page from viewPage().', $panel->getId(), DataLens::customReportModel()),
        );

        $view = $resource::getPages()['view'] ?? null;

        Assert::assertNotNull($view, sprintf('The resource [%s] on panel [%s] has no view page: return the page from viewPage().', $resource, $panel->getId()));

        return $view->getPage();
    }
}
