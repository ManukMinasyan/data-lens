<?php

use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Jobs\GenerateAndSendReportJob;
use Padmission\DataLens\Jobs\GenerateScheduledExportJob;
use Padmission\DataLens\Jobs\MergeExportPartsJob;
use Padmission\DataLens\Jobs\NotifyExportCompleteJob;
use Padmission\DataLens\Jobs\StreamingExportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Services\ExportRangePartitioner;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Spatie\SimpleExcel\SimpleExcelReader;

test('export rows use the saved requester rather than the ambient user', function (string $mode): void {
    $requester = User::factory()->create(['name' => 'Allowed requester row']);
    $ambient = auth()->user();
    auth()->setUser($requester);
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $requester->id,
        'data_model' => User::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
    $schedule = CustomReportSchedule::factory()->create(['custom_report_id' => $report->id, 'creator_id' => $requester->id, 'export_format' => 'csv']);
    $history = CustomReportScheduleHistory::factory()->create(['report_schedule_id' => $schedule->id]);
    $export = requesterExport($report, $requester, 'requester.csv');
    auth()->setUser($ambient);
    $scopes = User::getAllGlobalScopes();
    User::addGlobalScope('requester', fn (Builder $query) => $query->when(auth()->check(), fn (Builder $query) => $query->whereKey(auth()->id())));
    Storage::fake('local');

    try {
        match ($mode) {
            'scheduled' => (new GenerateScheduledExportJob($schedule, $history))->handle(app(StreamingExportWriter::class)),
            'range' => (new ExportRangeJob($export, 0, User::query()->withoutGlobalScopes()->max('id'), 0))->handle(app(StreamingExportWriter::class)),
            default => (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class)),
        };
        $path = match ($mode) {
            'scheduled' => $history->fresh()->metadata['file_path'],
            'range' => ExportRangeJob::partPath($export, 0),
            default => 'requester.csv',
        };
        $reader = SimpleExcelReader::create(Storage::disk('local')->path($path));
        $rows = $mode === 'range'
            ? $reader->noHeaderRow()->getRows()->pluck(0)->all()
            : $reader->getRows()->pluck('Name')->all();

        expect($rows)->toBe(['Allowed requester row'])
            ->and(auth()->id())->toBe($ambient->id);
    } finally {
        User::setAllGlobalScopes($scopes);
    }
})->with(['single', 'range', 'scheduled']);

test('every range part carries the requester', function (): void {
    $user = auth()->user();
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
    User::factory()->count(2)->create();
    config()->set('data-lens.exports.chunk_rows', 1);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'xlsx', $user, 'requester.xlsx'))->handle(app(ExportRangePartitioner::class));

    $batch = Bus::batched(fn ($batch): bool => true)->sole();
    expect($batch->jobs)->toHaveCount(3);
    foreach ($batch->jobs as $part) {
        expect($part->export->user_id)->toBe($user->id);
    }
});

test('exports refuse absent deleted and unauthorized requesters before writing', function (string $state): void {
    $owner = auth()->user();
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $owner->id,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
    $user = $state === 'absent' ? null : User::factory()->create();
    $export = requesterExport($report, $user, 'refused.csv');
    if ($state === 'deleted') {
        $user->delete();
    }
    Storage::fake('local');

    expect(fn () => (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class)))->toThrow(AuthorizationException::class);
    Storage::disk('local')->assertMissing('refused.csv');
    expect(auth()->id())->toBe($owner->id);
})->with(['absent', 'deleted', 'unauthorized']);

test('nested export contexts restore guards panel and tenant on success and failure', function (bool $fail): void {
    $originalUser = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $requester->id]);
    $panel = Panel::make()->id('context-export')->authGuard('export');
    filament()->registerPanel($panel);
    config()->set('auth.guards.export', ['driver' => 'session', 'provider' => 'users']);
    $guardUser = User::factory()->create();
    Auth::guard('export')->setUser($guardUser);
    $originalPanel = filament()->getCurrentPanel();
    $originalTenant = filament()->getTenant();
    Context::add('tenant_id', 'original-tenant');
    $report->update(['panel_id' => 'context-export']);
    $context = app(ExportContext::class);

    $run = fn () => $context->run($report, $requester->id, function () use ($context, $report, $requester, $fail): void {
        expect(auth()->id())->toBe($requester->id)
            ->and(filament()->getCurrentPanel()->getId())->toBe('context-export');
        $context->run($report, $requester->id, function () use ($fail): void {
            Context::add('tenant_id', 'nested-tenant');
            if ($fail) {
                throw new RuntimeException('Synthetic failure');
            }
        });
        expect(Context::get('tenant_id'))->toBe('original-tenant');
    });
    $fail ? expect($run)->toThrow(RuntimeException::class, 'Synthetic failure') : $run();

    expect(Auth::getDefaultDriver())->toBe('web')
        ->and(auth()->id())->toBe($originalUser->id)
        ->and(Auth::guard('export')->id())->toBe($guardUser->id)
        ->and(filament()->getCurrentPanel())->toBe($originalPanel)
        ->and(filament()->getTenant())->toBe($originalTenant)
        ->and(Context::get('tenant_id'))->toBe('original-tenant');
})->with([false, true]);

test('revoked sharing and a failed context setup cannot reuse cached permissions or leak state', function (): void {
    $owner = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($requester);
    $report->load('users');
    $job = new StreamingExportJob(requesterExport($report, $requester, 'revoked.csv'));
    $report->users()->detach($requester);
    Context::forget('tenant_id');

    expect(fn () => $job->handle(app(StreamingExportWriter::class)))->toThrow(AuthorizationException::class);
    expect(auth()->id())->toBe($owner->id)->and(Context::has('tenant_id'))->toBeFalse();
});

test('the merge refuses a requester whose report access was revoked after the parts were written', function (): void {
    $owner = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $owner->id,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
    $report->users()->attach($requester);
    Storage::fake('local');
    $export = requesterExport($report, $requester, 'revoked-merge.csv');
    (new ExportRangeJob($export, $owner->id, $requester->id, 0))->handle(app(StreamingExportWriter::class));
    $report->users()->detach($requester);
    Bus::fake();

    $job = (new MergeExportPartsJob($export->fresh(), 1))->withFakeQueueInteractions();
    $job->handle();

    $job->assertFailedWith(AuthorizationException::class);
    $job->failed(new AuthorizationException('revoked'));
    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and(Storage::disk('local')->exists('revoked-merge.csv'))->toBeFalse();
    Bus::assertDispatchedTimes(DataLens::notifyExportFailedJobClass(), 1);
    Bus::assertNotDispatched(NotifyExportCompleteJob::class);
});

test('a requester whose access is revoked while the file is written gets no file and no completion notice', function (string $job): void {
    $owner = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $owner->id,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
    $report->users()->attach($requester);
    Storage::fake('local');
    $export = requesterExport($report, $requester, 'revoked-while-writing.csv');

    if ($job === 'merge') {
        (new ExportRangeJob($export, $owner->id, $requester->id, 0))->handle(app(StreamingExportWriter::class));
        $export->refresh();
    }

    Bus::fake();
    $revoke = fn () => $report->users()->detach($requester);
    $running = ($job === 'merge' ? new RevokingMergeExportPartsJob($export, 1) : new RevokingStreamingExportJob($export))
        ->revokeAfterStoring($revoke)
        ->withFakeQueueInteractions();

    $job === 'merge' ? $running->handle() : $running->handle(app(StreamingExportWriter::class));

    $running->assertFailedWith(AuthorizationException::class);
    $running->failed(new AuthorizationException('revoked'));
    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and(Storage::disk('local')->exists('revoked-while-writing.csv'))->toBeFalse();
    Bus::assertNotDispatched(NotifyExportCompleteJob::class);
    Bus::assertDispatchedTimes(DataLens::notifyExportFailedJobClass(), 1);
})->with(['merge', 'streaming']);

test('export context preserves a custom authentication resolver', function (bool $fail): void {
    $ambient = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $requester->id]);
    Auth::resolveUsersUsing(fn () => $ambient);
    $resolver = Auth::userResolver();
    $run = fn () => app(ExportContext::class)->run($report, $requester->id, function () use ($requester, $fail): void {
        expect(app(Authenticatable::class)->getAuthIdentifier())->toBe($requester->id);
        if ($fail) {
            throw new RuntimeException('Synthetic failure');
        }
    });

    $fail ? expect($run)->toThrow(RuntimeException::class, 'Synthetic failure') : $run();

    expect(Auth::userResolver())->toBe($resolver)
        ->and(app(Authenticatable::class)->getAuthIdentifier())->toBe($ambient->id);
})->with([false, true]);

test('export context leaves a logged out session logged out', function (): void {
    $ambient = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $requester->id]);
    $guard = Auth::guard();
    $guard->logoutCurrentDevice();
    session()->put($guard->getName(), $ambient->id);
    expect($guard->user())->toBeNull();

    app(ExportContext::class)->run($report, $requester->id, function () use ($requester): void {
        expect(auth()->id())->toBe($requester->id);
    });

    expect(Auth::guard()->user())->toBeNull();
});

test('restoring export context does not authenticate the ambient user again', function (): void {
    $ambient = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $requester->id]);
    $panel = filament()->getCurrentPanel();
    Event::listen(Authenticated::class, function (Authenticated $event) use ($ambient): void {
        if ($event->user->getAuthIdentifier() === $ambient->id) {
            throw new RuntimeException('Ambient authentication must not fire during cleanup');
        }
    });

    $result = app(ExportContext::class)->run($report, $requester->id, function (): string {
        Context::add('tenant_id', 'temporary-tenant');

        return 'exported';
    });

    expect($result)->toBe('exported')
        ->and(auth()->id())->toBe($ambient->id)
        ->and(filament()->getCurrentPanel())->toBe($panel)
        ->and(Context::has('tenant_id'))->toBeFalse();
});

test('a refused scheduled entry point records terminal failure without exporting', function (): void {
    $owner = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $schedule = CustomReportSchedule::factory()->create(['custom_report_id' => $report->id]);
    $schedule->update(['creator_id' => $requester->id]);
    $history = CustomReportScheduleHistory::factory()->create([
        'report_schedule_id' => $schedule->id,
        'status' => ScheduleHistoryStatus::PENDING,
        'metadata' => ['manual_send' => true],
    ]);
    Storage::fake('local');

    expect(fn () => Bus::dispatchSync(new GenerateAndSendReportJob($schedule, $history)))
        ->toThrow(AuthorizationException::class);

    expect($history->fresh()->status)->toBe(ScheduleHistoryStatus::FAILED)
        ->and($history->fresh()->completed_at)->not->toBeNull()
        ->and($history->fresh()->error_message)->not->toBeEmpty()
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
});

test('export context restores ambient state when authentication rebinding throws', function (bool $failOnRestore): void {
    $requester = auth()->user();
    $report = CustomReport::factory()->createSimple(['creator_id' => $requester->id]);
    $originalAuth = app('auth');
    $originalDriver = app('auth.driver');
    $originalPanel = filament()->getCurrentPanel();
    Context::add('tenant_id', 'ambient-tenant');
    app()->rebinding('auth', function ($app, $manager) use ($originalAuth, $failOnRestore): void {
        if (($manager === $originalAuth) === $failOnRestore) {
            throw new RuntimeException('Synthetic rebinding failure');
        }
    });

    expect(fn () => app(ExportContext::class)->run($report, $requester->id, function (): void {
        Context::add('tenant_id', 'export-tenant');
    }))->toThrow(RuntimeException::class, 'Synthetic rebinding failure');

    expect(app('auth'))->toBe($originalAuth)
        ->and(Auth::getFacadeRoot())->toBe($originalAuth)
        ->and(app('auth.driver'))->toBe($originalDriver)
        ->and(Auth::getDefaultDriver())->toBe('web')
        ->and(filament()->getCurrentPanel())->toBe($originalPanel)
        ->and(Context::get('tenant_id'))->toBe('ambient-tenant');
})->with([false, true]);

test('a host streaming job subclass runs as the requester', function (): void {
    $requester = User::factory()->create(['name' => 'Subclass requester row']);
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $requester->id,
        'data_model' => User::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value]],
    ]);
    $export = requesterExport($report, $requester, 'subclass.csv');
    $scopes = User::getAllGlobalScopes();
    User::addGlobalScope('requester', fn (Builder $query) => $query->when(auth()->check(), fn (Builder $query) => $query->whereKey(auth()->id())));
    Storage::fake('local');

    try {
        (new HostStreamingExportJob($export))->handle(app(StreamingExportWriter::class));
        $rows = SimpleExcelReader::create(Storage::disk('local')->path('subclass.csv'))->getRows()->pluck('Name')->all();

        expect($rows)->toBe(['Subclass requester row']);
    } finally {
        User::setAllGlobalScopes($scopes);
    }
});

test('export requester lookup respects host user filters', function (): void {
    $requester = User::factory()->create(['name' => 'Disabled requester']);
    $report = CustomReport::factory()->createSimple(['creator_id' => $requester->id]);
    $export = requesterExport($report, $requester, 'disabled.csv');
    $scopes = User::getAllGlobalScopes();
    User::addGlobalScope('active_requester', fn (Builder $query) => $query->where('users.name', '!=', 'Disabled requester'));
    Storage::fake('local');

    try {
        expect(fn () => (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class)))->toThrow(AuthorizationException::class, 'The export requester is unavailable.');
        Storage::disk('local')->assertMissing('disabled.csv');
    } finally {
        User::setAllGlobalScopes($scopes);
    }
});

test('scheduled exports report an unavailable report without exposing a PHP type error', function (bool $entry): void {
    $report = CustomReport::factory()->createSimple(['creator_id' => auth()->id()]);
    $schedule = CustomReportSchedule::factory()->create(['custom_report_id' => $report->id, 'creator_id' => auth()->id()]);
    $history = CustomReportScheduleHistory::factory()->create(['report_schedule_id' => $schedule->id, 'metadata' => ['manual_send' => true]]);
    $scopes = CustomReport::getAllGlobalScopes();
    CustomReport::addGlobalScope('unavailable_report', fn (Builder $query) => $query->whereKeyNot($report->id));
    $job = $entry ? new GenerateAndSendReportJob($schedule, $history) : new GenerateScheduledExportJob($schedule, $history);

    try {
        expect(fn () => $entry ? $job->handle() : $job->handle(app(StreamingExportWriter::class)))
            ->toThrow(AuthorizationException::class, 'Export report is unavailable.');
    } finally {
        CustomReport::setAllGlobalScopes($scopes);
    }
})->with([true, false]);

test('export context keeps panel sentinel and named panel errors', function (string $panelId): void {
    $report = CustomReport::factory()->createSimple(['creator_id' => auth()->id()]);
    $report->update(['panel_id' => $panelId]);
    $originalPanel = filament()->getCurrentPanel();
    $run = fn () => app(ExportContext::class)->run($report, auth()->id(), function () use ($originalPanel): string {
        expect(filament()->getCurrentPanel())->toBe($originalPanel);

        return 'allowed';
    });

    if ($panelId === '0') {
        expect($run())->toBe('allowed');
    } else {
        expect($run)->toThrow(RuntimeException::class, "Filament panel '{$panelId}' is not registered for report export.");
    }
    expect(filament()->getCurrentPanel())->toBe($originalPanel);
})->with(['0', 'missing-export-panel']);

test('a refused range part leaves failure notification to the batch', function (): void {
    $report = CustomReport::factory()->createSimple(['creator_id' => auth()->id()]);
    $requester = User::factory()->create();
    $report->users()->attach($requester);
    Storage::fake('local');
    $export = requesterExport($report, $requester, 'part.csv');
    (new ExportRangeJob($export, 0, 1, 0))->handle(app(StreamingExportWriter::class));
    Storage::disk('local')->delete(ExportRangeJob::partPath($export, 0));
    $report->users()->detach($requester);
    Bus::fake();

    expect(fn () => (new ExportRangeJob($export, 0, 1, 0))->handle(app(StreamingExportWriter::class)))->toThrow(AuthorizationException::class);

    Storage::disk('local')->assertMissing(ExportRangeJob::partPath($export, 0));
    Bus::assertNotDispatched(DataLens::notifyExportFailedJobClass());
});

test('requester lookup uses the saved report tenant rather than ambient context', function (): void {
    $ambient = auth()->user();
    $requester = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $requester->id]);
    config()->set(['data-lens.tenant_aware' => true, 'data-lens.column_names.tenant_foreign_key' => 'creator_id']);
    Context::add('tenant_id', $ambient->id);
    $scopes = User::getAllGlobalScopes();
    User::addGlobalScope('tenant_requester', fn (Builder $query) => $query->whereKey(Context::get('tenant_id', 0)));

    try {
        $result = app(ExportContext::class)->run($report, $requester->id, fn () => auth()->id());
        expect($result)->toBe($requester->id)
            ->and(Context::get('tenant_id'))->toBe($ambient->id)
            ->and(auth()->id())->toBe($ambient->id);
    } finally {
        User::setAllGlobalScopes($scopes);
    }
});

test('host export context can bind tenant and agency with the resolved requester', function (): void {
    $user = auth()->user();
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
    $context = new class extends ExportContext
    {
        public int | string | null $boundRequester = null;

        protected function bindTenant(CustomReport $report, Model & Authenticatable $user): void
        {
            parent::bindTenant($report, $user);
            $this->boundRequester = $user->getAuthIdentifier();
        }
    };

    expect($context->run($report, $user->id, fn (): int | string | null => $context->boundRequester))->toBe($user->id);
});

function requesterExport(CustomReport $report, ?User $requester, string $filePath): DataLensExport
{
    return DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'user_type' => $requester?->getMorphClass(),
        'user_id' => $requester?->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'file_path' => $filePath,
    ]);
}

trait RevokesAccessAfterStoring
{
    private ?Closure $revoke = null;

    public function revokeAfterStoring(Closure $revoke): static
    {
        $this->revoke = $revoke;

        return $this;
    }

    protected function storeExportFile(string $tempPath, string $filePath, string $disk): void
    {
        parent::storeExportFile($tempPath, $filePath, $disk);

        if ($this->revoke !== null) {
            ($this->revoke)();
        }
    }
}

class RevokingMergeExportPartsJob extends MergeExportPartsJob
{
    use RevokesAccessAfterStoring;
}

class RevokingStreamingExportJob extends StreamingExportJob
{
    use RevokesAccessAfterStoring;
}

class HostStreamingExportJob extends StreamingExportJob
{
    public function middleware(): array
    {
        return [];
    }
}
