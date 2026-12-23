<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Testing\ReportDraftContract;
use Padmission\DataLens\Testing\ReportDraftHost;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as HostCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Resources\LeakyViewCustomReport;
use PHPUnit\Framework\ExpectationFailedException;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataContainer;
use Spatie\LaravelData\Transformers\EnumTransformer;

uses(RefreshDatabase::class);

class ReportDraftTestHost extends ReportDraftHost
{
    private ?Tenant $tenant = null;

    public function __construct(
        private readonly string $reportModel = CustomReport::class,
        private readonly bool $wiresReportModel = true,
        private readonly bool $dataLensTenantAware = false,
        private readonly ?string $declaredTenantKey = null,
        private readonly ?string $declaredViewPage = null,
        private readonly string $declaredPanelId = 'test',
        private readonly ?string $declaredDataModel = null,
    ) {}

    public function configure(): void
    {
        if ($this->wiresReportModel) {
            DataLens::useCustomReportModel($this->reportModel);
        }

        if (! $this->dataLensTenantAware) {
            return;
        }

        $this->tenant = Tenant::create(['name' => 'Contract tenant']);

        config([
            'data-lens.tenant_aware' => true,
            'data-lens.cache.tenant_resolver' => fn (): int => $this->tenant->id,
        ]);
    }

    public function reportModel(): string
    {
        return $this->reportModel;
    }

    public function creator(): Model & Authenticatable
    {
        return $this->user();
    }

    public function colleague(): Model & Authenticatable
    {
        return $this->user();
    }

    public function panelId(): ?string
    {
        return $this->declaredPanelId;
    }

    public function viewPage(): ?string
    {
        return $this->declaredViewPage;
    }

    public function dataModel(): ?string
    {
        return $this->declaredDataModel;
    }

    public function tenantKey(): ?string
    {
        return $this->declaredTenantKey;
    }

    public function currentTenantId(): mixed
    {
        return $this->tenant?->id;
    }

    private function user(): User
    {
        return User::factory()->create($this->tenant === null ? [] : ['tenant_id' => $this->tenant->id]);
    }
}

function resetContractDataContainer(): void
{
    $property = new ReflectionProperty(DataContainer::class, 'instance');
    $property->setValue(null, (new ReflectionClass(DataContainer::class))->newInstanceWithoutConstructor());
}

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));
    config(['data.transformers' => [BackedEnum::class => EnumTransformer::class]]);
    app()->forgetInstance(DataConfig::class);
    resetContractDataContainer();

    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models']);
});

afterEach(function (): void {
    DataLens::useCustomReportModel(CustomReport::class);
    resetContractDataContainer();
});

describe('a host on the package report model', function (): void {
    $host = new ReportDraftTestHost;

    beforeEach(fn () => $host->configure());

    ReportDraftContract::run($host);
});

describe('a host with its own report model', function (): void {
    $host = new ReportDraftTestHost(reportModel: HostCustomReport::class);

    beforeEach(fn () => $host->configure());

    ReportDraftContract::run($host);
});

describe('a tenancy host', function (): void {
    $host = new ReportDraftTestHost(dataLensTenantAware: true, declaredTenantKey: 'tenant_id');

    beforeEach(fn () => $host->configure());

    ReportDraftContract::run($host);
});

describe('a host whose models allowlist leaves users out', function (): void {
    $host = new ReportDraftTestHost(declaredDataModel: Post::class);

    beforeEach(function () use ($host): void {
        config(['data-lens.included_models' => [Post::class]]);
        $host->configure();
    });

    ReportDraftContract::run($host);

    it('fails on the user model by default', function (): void {
        $host = new ReportDraftTestHost;
        $host->configure();

        expect(fn () => ReportDraftContract::assertDraftCreated($host))
            ->toThrow(InvalidReportDefinition::class);
    });
});

describe('a mis-wired host', function (): void {
    it('fails when the host model is declared but Data Lens stays on the base model', function (): void {
        $host = new ReportDraftTestHost(reportModel: HostCustomReport::class, wiresReportModel: false);
        $host->configure();

        expect(fn () => ReportDraftContract::assertReportModel($host))
            ->toThrow(ExpectationFailedException::class, 'call DataLens::useCustomReportModel');
        expect(fn () => ReportDraftContract::assertDraftCreated($host))
            ->toThrow(ExpectationFailedException::class, 'createDraft built a');
    });

    it('fails when Data Lens is tenant aware but the host declares no tenant key', function (): void {
        $host = new ReportDraftTestHost(dataLensTenantAware: true);
        $host->configure();

        expect(fn () => ReportDraftContract::assertTenancy($host))
            ->toThrow(ExpectationFailedException::class, 'the host declares no tenant key');
    });

    it('fails when the host declares a tenant key but Data Lens is not tenant aware', function (): void {
        $host = new ReportDraftTestHost(declaredTenantKey: 'tenant_id');
        $host->configure();

        expect(fn () => ReportDraftContract::assertTenancy($host))
            ->toThrow(ExpectationFailedException::class, 'Data Lens is not tenant aware');
    });

    it('fails when the host tenant key is not the Data Lens tenant column', function (): void {
        $host = new ReportDraftTestHost(dataLensTenantAware: true, declaredTenantKey: 'organization_id');
        $host->configure();

        expect(fn () => ReportDraftContract::assertTenancy($host))
            ->toThrow(ExpectationFailedException::class, 'differs from the Data Lens tenant column');
    });

    it('fails when the view page answers a colleague something other than 404 for a draft', function (): void {
        $host = new ReportDraftTestHost(declaredViewPage: LeakyViewCustomReport::class);
        $host->configure();

        expect(fn () => ReportDraftContract::assertDraftIsNotFoundForColleague($host))
            ->toThrow(ExpectationFailedException::class, "does not answer 404 to a colleague opening the creator's draft");
    });

    it('fails when a published report shared with a colleague does not open for them', function (): void {
        $host = new ReportDraftTestHost;
        $host->configure();
        config(['data-lens.features.sharing.user_sharing_enabled' => false]);

        expect(fn () => ReportDraftContract::assertSharedReportOpensForColleague($host))
            ->toThrow(ExpectationFailedException::class, "the host's view policy refuses them");
    });

    it('fails when the host names a panel that is not registered', function (): void {
        $host = new ReportDraftTestHost(declaredPanelId: 'missing');
        $host->configure();

        expect(fn () => ReportDraftContract::assertDraftIsNotFoundForColleague($host))
            ->toThrow(ExpectationFailedException::class, 'No Filament panel with the id [missing]');
    });
});
