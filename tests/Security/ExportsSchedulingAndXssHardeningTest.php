<?php

declare(strict_types=1);

use Carbon\Carbon;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Padmission\DataLens\Casts\AbstractDataCollectionCast;
use Padmission\DataLens\Columns\Form\ColumnValidationRules;
use Padmission\DataLens\Concerns\NormalizesCsvValues;
use Padmission\DataLens\Data\ApiSettingsData;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Filters\Table\Strategies\Aggregate\TextConditionHandler;
use Padmission\DataLens\Filters\Table\Strategies\TextFilterStrategy;
use Padmission\DataLens\Filters\TableRepeater\Utils\FilterTextRepresentation;
use Padmission\DataLens\Jobs\GenerateScheduledExportJob;
use Padmission\DataLens\Jobs\SendScheduledReportEmailsJob;
use Padmission\DataLens\Mail\ReportEmail;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\RRuleService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\ExportPaths;
use Padmission\DataLens\Support\MarkdownEscaper;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;
use Spatie\LaravelData\Casts\Uncastable;
use Spatie\LaravelData\Support\Creation\CreationContextFactory;
use Spatie\LaravelData\Support\DataConfig;

uses(TestCase::class);

enum MaliciousBackedEnum: string
{
    case FORMULA = '=HYPERLINK("http://evil.test","click")';
}

enum SignedIntBackedEnum: int
{
    case SRO = -1;
}

describe('Export and scheduled download hardening', function (): void {
    test('ExportDownloadController rejects paths outside Data Lens export directories and sets nosniff', function (): void {
        Storage::fake('local');
        config(['data-lens.storage_disk' => 'local']);

        Storage::disk('local')->put('secrets/env.txt', 'SECRET');
        Storage::disk('local')->put('data-lens/exports/1/2026-12/report.csv', "a,b\n1,2\n");

        $outsideUrl = URL::temporarySignedRoute('data-lens.export.download', now()->addHour(), [
            'path' => 'secrets/env.txt',
        ]);
        $this->get($outsideUrl)->assertNotFound();

        $traversalUrl = URL::temporarySignedRoute('data-lens.export.download', now()->addHour(), [
            'path' => 'data-lens/exports/../../secrets/env.txt',
        ]);
        $this->get($traversalUrl)->assertNotFound();

        $owner = User::factory()->create();
        $validUrl = URL::temporarySignedRoute('data-lens.export.download', now()->addHour(), [
            'path' => 'data-lens/exports/1/2026-12/report.csv',
            'user' => (string) $owner->id,
            'user_type' => $owner->getMorphClass(),
        ]);
        $response = $this->actingAs($owner)->get($validUrl);
        $response->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    });

    test('ReportDownloadController rejects traversal filenames and never reads from disk root', function (): void {
        Storage::fake('local');
        config(['data-lens.storage_disk' => 'local']);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        // Put a file directly at disk root (not under custom-reports/{id}/)
        Storage::disk('local')->put('root-secret.csv', 'SECRET');

        $rootUrl = URL::temporarySignedRoute('data-lens.report.download', now()->addHour(), [
            'schedule' => $schedule->id,
            'filename' => 'root-secret.csv',
        ]);
        $this->get($rootUrl)->assertNotFound();

        // Valid schedule file succeeds with nosniff header
        Storage::disk('local')->put("custom-reports/{$schedule->id}/scheduled.csv", "a,b\n1,2\n");

        $validUrl = URL::temporarySignedRoute('data-lens.report.download', now()->addHour(), [
            'schedule' => $schedule->id,
            'filename' => 'scheduled.csv',
        ]);
        $this->get($validUrl)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        Storage::disk('local')->put("custom-reports/{$schedule->id}/scheduled_sales..2026-12-02.csv", "a,b\n1,2\n");
        $dottedUrl = URL::temporarySignedRoute('data-lens.report.download', now()->addHour(), [
            'schedule' => $schedule->id,
            'filename' => 'scheduled_sales..2026-12-02.csv',
        ]);
        $this->get($dottedUrl)->assertOk();
    });

    test('scheduled and manual export filenames sanitize traversal and unsafe characters', function (): void {
        config([
            'data-lens.filename_templates.scheduling' => 'scheduled_{schedule_name}_{date}',
            'data-lens.filename_templates.exports' => 'report_{report_name}_{time}',
        ]);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'name' => '../../Evil Report "Name"',
        ]);
        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'name' => '../../etc/passwd"; evil',
            'export_format' => 'csv',
        ]);
        $schedule->setRelation('customReport', $report);

        $history = new CustomReportScheduleHistory;
        $job = new class($schedule, $history) extends GenerateScheduledExportJob
        {
            public function exposedFileName(): string
            {
                return $this->generateFileName();
            }
        };

        $scheduledFileName = $job->exposedFileName();
        expect($scheduledFileName)->not->toContain('/')
            ->and($scheduledFileName)->not->toContain('..')
            ->and($scheduledFileName)->not->toContain('"')
            ->and($scheduledFileName)->toEndWith('.csv');

        $exportFileName = ResultsRelationManager::generateExportFileName($report);
        expect($exportFileName)->not->toContain(':')
            ->and($exportFileName)->not->toContain('/')
            ->and($exportFileName)->not->toContain('..');
    });

    test('export filenames keep a report, schedule or template named 0', function (string $scheduledTemplate, string $exportTemplate, string $expectedScheduled, string $expectedExport): void {
        config([
            'data-lens.filename_templates.scheduling' => $scheduledTemplate,
            'data-lens.filename_templates.exports' => $exportTemplate,
        ]);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id, 'name' => '0']);
        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'name' => '0',
            'export_format' => 'csv',
        ]);
        $schedule->setRelation('customReport', $report);

        $job = new class($schedule, new CustomReportScheduleHistory) extends GenerateScheduledExportJob
        {
            public function exposedFileName(): string
            {
                return $this->generateFileName();
            }
        };

        expect($job->exposedFileName())->toBe($expectedScheduled)
            ->and(ResultsRelationManager::generateExportFileName($report))->toBe($expectedExport);
    })->with([
        'names of 0' => ['scheduled_{report_name}_{schedule_name}', 'report_{report_name}', 'scheduled_0_0.csv', 'report_0'],
        'templates of 0' => ['0', '0', '0.csv', '0'],
    ]);

    test('export part paths are built server-side and always stay inside the temp export directory', function (): void {
        $path = ExportPaths::exportPart(42, '2026-12-04', 3);

        expect($path)->toBe('data-lens/temp-exports/2026-12-04/export-42/part-3.csv')
            ->and(ExportPaths::isSafeTempPath($path))->toBeTrue()
            ->and(ExportPaths::isSafeTempPath('important/keep-me.csv'))->toBeFalse()
            ->and(ExportPaths::isSafeTempPath('data-lens/temp-exports/../exports/1/x.csv'))->toBeFalse()
            ->and(ExportPaths::isSafeTempPath('/data-lens/temp-exports/x.csv'))->toBeFalse();
    });
});

describe('CSV formula injection hardening', function (): void {
    test('sanitizes leading whitespace formulas and BackedEnum values while keeping ordinary values', function (): void {
        $normalizer = new class
        {
            use NormalizesCsvValues;

            public function normalize(mixed $value): string
            {
                return $this->normalizeForCsv($value);
            }
        };

        expect($normalizer->normalize('  =SUM(A1:A2)'))->toBe("'  =SUM(A1:A2)")
            ->and($normalizer->normalize(' -12.00'))->toBe("' -12.00")
            ->and($normalizer->normalize('-12.00'))->toBe("'-12.00")
            ->and($normalizer->normalize('+1'))->toBe("'+1")
            ->and($normalizer->normalize('@SUM(A1)'))->toBe("'@SUM(A1)")
            ->and($normalizer->normalize("\tcmd"))->toBe("'\tcmd")
            ->and($normalizer->normalize("\rcmd"))->toBe("'\rcmd")
            ->and($normalizer->normalize('% complete'))->toBe('% complete')
            ->and($normalizer->normalize('|calc'))->toBe('|calc')
            ->and($normalizer->normalize('50%'))->toBe('50%')
            ->and($normalizer->normalize(MaliciousBackedEnum::FORMULA))->toBe("'=HYPERLINK(\"http://evil.test\",\"click\")")
            ->and($normalizer->normalize(SignedIntBackedEnum::SRO))->toBe('-1')
            ->and($normalizer->normalize('normal text'))->toBe('normal text');
    });

    test('neutralizes formula cells that contain invalid UTF-8 bytes', function (): void {
        $normalizer = new class
        {
            use NormalizesCsvValues;

            public function normalize(mixed $value): string
            {
                return $this->normalizeForCsv($value);
            }
        };

        expect($normalizer->normalize('=1+1' . chr(0xE9)))->toBe("'=1+1" . chr(0xE9))
            ->and($normalizer->normalize(' -cmd' . chr(0xFF)))->toBe("' -cmd" . chr(0xFF));
    });
});

describe('RRULE DoS and scheduling email hardening', function (): void {
    test('RRuleService rejects disallowed frequencies and extreme DTSTART/COUNT values cleanly', function (): void {
        $service = app(RRuleService::class);

        expect(fn () => $service->parseRRule('FREQ=SECONDLY;INTERVAL=1'))
            ->toThrow(InvalidArgumentException::class);

        expect(fn () => $service->getNextOccurrence('FREQ=HOURLY;INTERVAL=1', Carbon::now()))
            ->toThrow(InvalidArgumentException::class);

        expect(fn () => $service->getNextOccurrence('DTSTART:00010101T000000Z' . "\n" . 'RRULE:FREQ=DAILY;INTERVAL=1', Carbon::now()))
            ->toThrow(InvalidArgumentException::class);

        expect(fn () => $service->getNextOccurrence('FREQ=DAILY;COUNT=999999', Carbon::now()))
            ->toThrow(InvalidArgumentException::class);

        expect(fn () => $service->parseRRule('FREQ=DAILY;COUNT=999999'))
            ->toThrow(InvalidArgumentException::class);

        // Multi-decade valid DTSTART with unit interval resolves instantaneously
        $after = Carbon::parse('2026-12-02 10:00:00 UTC');
        $next = $service->getNextOccurrence('DTSTART:19950101T090000Z' . "\n" . 'RRULE:FREQ=DAILY;INTERVAL=1', $after);

        expect($next)->not->toBeNull()
            ->and($next->format('Y-m-d H:i'))->toBe('2026-12-03 09:00');
    });

    test('fast-forwarding an old DTSTART keeps the day, weekday and month it implies', function (string $rrule, string $expected): void {
        $after = Carbon::parse('2026-12-02 10:00:00 UTC');

        $next = app(RRuleService::class)->getNextOccurrence($rrule, $after);

        expect($next?->format('Y-m-d H:i'))->toBe($expected);
    })->with([
        'monthly on the 31st' => ["DTSTART:20000131T090000Z\nRRULE:FREQ=MONTHLY", '2026-12-31 09:00'],
        'weekly on Thursday' => ["DTSTART:20000106T090000Z\nRRULE:FREQ=WEEKLY", '2026-12-03 09:00'],
        'yearly on Feb 29' => ["DTSTART:20000229T090000Z\nRRULE:FREQ=YEARLY", '2028-02-29 09:00'],
        'yearly in March on its start day' => ["DTSTART:20000315T090000Z\nRRULE:FREQ=YEARLY;BYMONTH=3", '2027-03-15 09:00'],
        'monthly explicit day' => ["DTSTART:20000101T090000Z\nRRULE:FREQ=MONTHLY;BYMONTHDAY=15", '2026-12-15 09:00'],
    ]);

    test('fast-forwarding an old DTSTART keeps its time when the advanced start falls in a DST gap', function (): void {
        $next = app(RRuleService::class)->getNextOccurrence(
            "DTSTART;TZID=America/New_York:20200101T023000\nRRULE:FREQ=DAILY",
            Carbon::parse('2026-03-10 12:00', 'America/New_York'),
        );

        expect($next?->format('Y-m-d H:i'))->toBe('2026-03-11 02:30');
    });

    test('a COUNT-limited rule that started in the 1970s still finds its next occurrence', function (): void {
        $next = app(RRuleService::class)->getNextOccurrence(
            "DTSTART:19700101T090000Z\nRRULE:FREQ=YEARLY;COUNT=100",
            Carbon::parse('2026-12-03 00:00:00 UTC'),
        );

        expect($next?->format('Y-m-d H:i'))->toBe('2027-01-01 09:00');
    });

    test('SendScheduledReportEmailsJob skips downloading oversized files to local temp disk', function (): void {
        Storage::fake('local');
        config([
            'data-lens.storage_disk' => 'local',
            'data-lens.scheduling.max_attachment_size' => 1, // 1 KB
        ]);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);
        $history = CustomReportScheduleHistory::create([
            'report_schedule_id' => $schedule->id,
            'executed_at' => now(),
            'status' => ScheduleHistoryStatus::GENERATED,
            'file_size' => 5 * 1024 * 1024, // 5 MB > 1 KB limit
            'metadata' => ['file_path' => "custom-reports/{$schedule->id}/big.csv"],
        ]);

        $calledGetLocalFilePath = false;

        $job = new class($schedule, $history, $calledGetLocalFilePath) extends SendScheduledReportEmailsJob
        {
            public function __construct(
                CustomReportSchedule $schedule,
                CustomReportScheduleHistory $history,
                private bool &$calledFlag,
            ) {
                parent::__construct($schedule, $history);
            }

            protected function getLocalFilePath(string $storagePath): string
            {
                $this->calledFlag = true;

                return parent::getLocalFilePath($storagePath);
            }
        };

        $job->handle();

        expect($calledGetLocalFilePath)->toBeFalse();
    });

    test('ReportEmail derives fallback sender from app.url and neutralizes Markdown/HTML injection', function (): void {
        config([
            'app.url' => 'https://reports.trusted-app.test',
            'data-lens.scheduling.from_email' => null,
            'mail.from.address' => null,
        ]);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'name' => '[Phish](https://evil.test) <script>alert(1)</script>',
        ]);
        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);
        $schedule->setRelation('customReport', $report);

        $recipient = new CustomReportScheduleRecipient([
            'email' => 'recipient@example.com',
            'name' => '[Click Here](https://evil.test) ![track](https://evil.test/p.png)',
        ]);

        $mail = new ReportEmail(
            subject: 'Scheduled Report',
            body: "Hello\n\n[Reset Password](https://evil.test)\n![img](https://evil.test/x.png)\n<script>alert(1)</script>",
            filePath: null,
            fileName: null,
            schedule: $schedule,
            recipient: $recipient,
        );

        expect($mail->envelope()->from->address)->toBe('noreply@reports.trusted-app.test');

        $html = $mail->render();
        expect($html)->not->toContain('href="https://evil.test')
            ->and($html)->not->toContain('src="https://evil.test')
            ->and($html)->not->toContain('<script>');

        expect(MarkdownEscaper::escapeInline("Line1\nLine2"))->toBe('Line1 Line2');
    });

    test('ReportEmail keeps the plain-text part free of Markdown escapes', function (?string $body, string $expectedText): void {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id, 'name' => 'Q1_sales [draft]']);
        $schedule = CustomReportSchedule::factory()->make(['custom_report_id' => $report->id, 'creator_id' => $user->id]);
        $schedule->setRelation('customReport', $report);

        $mail = new ReportEmail(
            subject: 'Scheduled Report',
            body: $body,
            filePath: null,
            fileName: null,
            schedule: $schedule,
            recipient: new CustomReportScheduleRecipient(['email' => 'ann@example.com', 'name' => 'Ann_Lee & Co']),
        );

        $mail->assertSeeInText('Hello Ann_Lee & Co,')
            ->assertSeeInText($expectedText)
            ->assertDontSeeInText('\\')
            ->assertSeeInHtml('Hello Ann_Lee &amp; Co,', false)
            ->assertDontSeeInHtml('\\', false);
    })->with([
        'custom body' => ["See https://example.test/report_id\n*not bold*", "See https://example.test/report_id\n*not bold*"],
        'default body' => [null, 'Q1_sales [draft]'],
    ]);
});

describe('XSS, format validation, summary streaming, and LIKE escaping', function (): void {
    test('FilterTextRepresentation uses plain text operators and never instantiates non-Model classes', function (): void {
        $text = FilterTextRepresentation::forExpression([
            'type' => 'field_expression',
            'data' => [
                'field' => 'status',
                'operator' => 'equals',
                'value' => '<img src=x onerror=alert(1)>',
            ],
        ], stdClass::class);

        expect($text)->toContain('<img src=x onerror=alert(1)>')
            ->and(e($text))->not->toContain('<img');

        $gtText = FilterTextRepresentation::forExpression([
            'type' => 'field_expression',
            'data' => [
                'field' => 'total',
                'operator' => 'greater_than',
                'value' => 10,
            ],
        ]);

        expect($gtText)->toContain('>')
            ->and($gtText)->not->toContain('&gt;');
    });

    test('ColumnFormattingService prevents divide-by-zero and respects allow_html_column_format', function (): void {
        $service = app(ColumnFormattingService::class);

        $numericColumn = TextColumn::make('total');
        $service->applyFormatSettings($numericColumn, ['divide_by' => '0.5'], ColumnType::NUMBER);
        expect($numericColumn->formatState(100))->toBe(100);

        config(['data-lens.features.allow_html_column_format' => false]);
        $htmlColumn = TextColumn::make('bio');
        $service->applyFormatSettings($htmlColumn, ['html' => true], ColumnType::TEXT);
        expect($htmlColumn->isHtml())->toBeFalse();

        $validator = Validator::make(
            ['format' => ['divide_by' => 0]],
            ['format' => ColumnValidationRules::formatRules()],
        );
        expect($validator->fails())->toBeTrue();

        $htmlValidator = Validator::make(
            ['format' => ['html' => true, 'divide_by' => 100]],
            ['format' => ColumnValidationRules::formatRules()],
        );
        expect($htmlValidator->passes())->toBeTrue();
    });

    test('SummaryDataService streaming chunked path computes accurate aggregations and enforces max groups', function (): void {
        config([
            'data-lens.cache.lazy_collection_threshold' => 1,
            'data-lens.cache.chunk_size' => 2,
            'data-lens.cache.summary_max_groups' => 2,
        ]);

        $user = User::factory()->create();
        Order::factory()->create(['user_id' => $user->id, 'status' => 'paid', 'total' => 10]);
        Order::factory()->create(['user_id' => $user->id, 'status' => 'paid', 'total' => 30]);
        Order::factory()->create(['user_id' => $user->id, 'status' => 'pending', 'total' => 20]);
        Order::factory()->create(['user_id' => $user->id, 'status' => 'cancelled', 'total' => 99]);

        $report = CustomReport::factory()->createSimple([
            'creator_id' => $user->id,
            'data_model' => Order::class,
        ]);

        $summary = CustomReportSummary::create([
            'custom_report_id' => $report->id,
            'name' => 'Streaming Test',
            'type' => 'table',
            'cache_enabled' => false,
            'configuration' => [
                'grouping' => [
                    'columns' => [['field_name' => 'status']],
                ],
                'aggregations' => [
                    ['id' => 'cnt', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'id'],
                    ['id' => 'sum_total', 'function' => AggregateFunction::SUM->value, 'source_column' => 'total'],
                    ['id' => 'avg_total', 'function' => AggregateFunction::AVG->value, 'source_column' => 'total'],
                    ['id' => 'min_total', 'function' => AggregateFunction::MIN->value, 'source_column' => 'total'],
                    ['id' => 'max_total', 'function' => AggregateFunction::MAX->value, 'source_column' => 'total'],
                    ['id' => 'distinct_total', 'function' => AggregateFunction::COUNT_DISTINCT->value, 'source_column' => 'total'],
                ],
            ],
        ]);

        $results = app(SummaryDataService::class)->getSummaryData($summary);

        // Capped at summary_max_groups = 2
        expect($results)->toHaveCount(2);

        $paid = $results->firstWhere('status', 'paid');
        expect($paid)->not->toBeNull()
            ->and($paid['cnt'])->toBe(2)
            ->and((float) $paid['sum_total'])->toBe(40.0)
            ->and((float) $paid['avg_total'])->toBe(20.0)
            ->and((float) $paid['min_total'])->toBe(10.0)
            ->and((float) $paid['max_total'])->toBe(30.0)
            ->and($paid['distinct_total'])->toBe(2);
    });

    test('streaming summaries enforce the default 50000 group cap and allow opting out with 0', function (bool $hostConfigOmitsKey): void {
        if ($hostConfigOmitsKey) {
            config(['data-lens.cache' => Arr::except(config('data-lens.cache'), 'summary_max_groups')]);
        }
        config(['data-lens.cache.lazy_collection_threshold' => 1]);

        $user = User::factory()->create();
        $now = now()->toDateTimeString();
        foreach (array_chunk(range(1, 50001), 2000) as $ids) {
            DB::table('orders')->insert(array_map(fn (int $id): array => [
                'user_id' => $user->id, 'total' => $id, 'status' => 'paid', 'created_at' => $now, 'updated_at' => $now,
            ], $ids));
        }

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id, 'data_model' => Order::class]);
        $summary = CustomReportSummary::create([
            'custom_report_id' => $report->id,
            'name' => 'Every group',
            'type' => 'table',
            'cache_enabled' => false,
            'configuration' => [
                'grouping' => ['columns' => [['field_name' => 'total']]],
                'aggregations' => [['id' => 'cnt', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'id']],
            ],
        ]);

        expect(app(SummaryDataService::class)->getSummaryData($summary))->toHaveCount(50000);

        config(['data-lens.cache.summary_max_groups' => 0]);

        expect(app(SummaryDataService::class)->getSummaryData($summary))->toHaveCount(50001);
    })->with([
        'package config' => [false],
        'host config without the key' => [true],
    ]);

    test('streaming and in-memory summaries count the same distinct values', function (): void {
        $user = User::factory()->create();
        foreach (['1', '01', '1.0', '2', 'a', 'A'] as $status) {
            Order::factory()->create(['user_id' => $user->id, 'status' => $status, 'total' => 10]);
        }

        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id, 'data_model' => Order::class]);
        $summary = CustomReportSummary::create([
            'custom_report_id' => $report->id,
            'name' => 'Distinct parity',
            'type' => 'table',
            'cache_enabled' => false,
            'configuration' => [
                'grouping' => ['columns' => [['field_name' => 'user_id']]],
                'aggregations' => [
                    ['id' => 'distinct_status', 'function' => AggregateFunction::COUNT_DISTINCT->value, 'source_column' => 'status'],
                ],
            ],
        ]);

        config(['data-lens.cache.lazy_collection_threshold' => 100000]);
        $inMemory = app(SummaryDataService::class)->getSummaryData($summary)->sole()['distinct_status'];

        config(['data-lens.cache.lazy_collection_threshold' => 1]);
        $streamed = app(SummaryDataService::class)->getSummaryData($summary)->sole()['distinct_status'];

        expect($inMemory)->toBe(4)
            ->and($streamed)->toBe($inMemory);
    });

    test('TextFilterStrategy and TextConditionHandler escape SQL LIKE wildcards literally', function (): void {
        $user = User::factory()->create();
        Order::factory()->create(['user_id' => $user->id, 'status' => '100% legit', 'total' => 10]);
        Order::factory()->create(['user_id' => $user->id, 'status' => '1000 legit', 'total' => 20]);
        Order::factory()->create(['user_id' => $user->id, 'status' => 'a_b', 'total' => 30]);
        Order::factory()->create(['user_id' => $user->id, 'status' => 'axb', 'total' => 40]);

        $percentFilter = new FieldExpression(
            'field_expression',
            new FieldExpressionContent(
                field: 'status',
                operator: TextCondition::CONTAINS->value,
                value: '100%',
            ),
        );

        $percentMatches = (new TextFilterStrategy)
            ->apply(Order::query(), $percentFilter, Order::class)
            ->pluck('status')
            ->all();

        expect($percentMatches)->toBe(['100% legit']);

        $underscoreQuery = Order::query();
        (new TextConditionHandler)->apply($underscoreQuery, [
            'field' => 'status',
            'operator' => 'contains',
            'value' => 'a_b',
        ], 'where');

        expect($underscoreQuery->pluck('status')->all())->toBe(['a_b']);
    });

    test('TextFilterStrategy sends virtual column LIKE filters through the host query builder', function (string $operator, string $value, array $expected): void {
        $user = User::factory()->create();
        Order::factory()->create(['user_id' => $user->id, 'status' => 'north region', 'total' => 10]);
        Order::factory()->create(['user_id' => $user->id, 'status' => 'south region', 'total' => 20]);

        $model = new class extends Order
        {
            protected $table = 'orders';

            protected function newBaseQueryBuilder()
            {
                return new class($this->getConnection()) extends Builder
                {
                    public function where($column, $operator = null, $value = null, $boolean = 'and')
                    {
                        $column = $column === 'virtual::region' ? 'status' : $column;

                        return parent::where($column, ...array_slice(func_get_args(), 1));
                    }
                };
            }
        };

        $filter = new FieldExpression('field_expression', new FieldExpressionContent(
            field: 'virtual::region',
            operator: $operator,
            value: $value,
        ));

        $matches = (new TextFilterStrategy)
            ->apply($model->newQuery(), $filter, Order::class)
            ->orderBy('total')
            ->pluck('status')
            ->all();

        expect($matches)->toBe($expected);
    })->with([
        'contains' => [TextCondition::CONTAINS->value, 'north', ['north region']],
        'not contains' => [TextCondition::NOT_CONTAINS->value, 'north', ['south region']],
        'starts with' => [TextCondition::STARTS_WITH->value, 'south', ['south region']],
        'ends with' => [TextCondition::ENDS_WITH->value, 'region', ['north region', 'south region']],
    ]);

    test('ExportDownloadController enforces user and tenant binding on signed UI export links', function (): void {
        Storage::fake('local');
        config(['data-lens.storage_disk' => 'local']);

        $owner = User::factory()->create();
        $other = User::factory()->create();
        $path = 'data-lens/exports/' . $owner->id . '/2026-12/private.csv';
        Storage::disk('local')->put($path, "a,b\n1,2\n");

        $boundUrl = URL::temporarySignedRoute('data-lens.export.download', now()->addHour(), [
            'path' => $path,
            'user' => (string) $owner->id,
            'user_type' => $owner->getMorphClass(),
        ]);

        // Unauthenticated user cannot download
        $this->get($boundUrl)->assertForbidden();

        // Different authenticated user cannot download
        $this->actingAs($other)->get($boundUrl)->assertForbidden();

        // Requesting owner CAN download
        $this->actingAs($owner)->get($boundUrl)->assertOk();
    });

    test('allowed_recipient_domains restricts scheduled report recipients when configured', function (): void {
        config(['data-lens.scheduling.allowed_recipient_domains' => ['trusted.example', '.corp.example']]);

        expect(Utils::isAllowedRecipientEmail('alice@trusted.example'))->toBeTrue()
            ->and(Utils::isAllowedRecipientEmail('bob@sub.corp.example'))->toBeTrue()
            ->and(Utils::isAllowedRecipientEmail('evil@attacker.test'))->toBeFalse();
    });

    test('a scheduled send whose recipients the allowlist removes is recorded as a failure', function (): void {
        Mail::fake();
        config([
            'data-lens.scheduling.allowed_recipient_domains' => ['trusted.example'],
            'data-lens.scheduling.max_attachment_size' => 1,
        ]);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
        ]);
        CustomReportScheduleRecipient::create(['report_schedule_id' => $schedule->id, 'email' => 'evil@attacker.test']);
        foreach ([1, 2] as $hoursAgo) {
            CustomReportScheduleHistory::create([
                'report_schedule_id' => $schedule->id,
                'executed_at' => now()->subHours($hoursAgo),
                'status' => ScheduleHistoryStatus::FAILED,
            ]);
        }
        $history = CustomReportScheduleHistory::create([
            'report_schedule_id' => $schedule->id,
            'executed_at' => now(),
            'status' => ScheduleHistoryStatus::GENERATED,
            'file_size' => 5 * 1024,
            'metadata' => ['file_path' => "data-lens/exports/{$schedule->id}/report.csv"],
        ]);

        (new SendScheduledReportEmailsJob($schedule, $history))->handle();

        Mail::assertNothingSent();
        expect($history->refresh()->status)->toBe(ScheduleHistoryStatus::FAILED)
            ->and($history->error_message)->toBe(__('data-lens::data-lens.service_errors.no_allowed_recipients'))
            ->and($schedule->refresh()->last_success_at)->toBeNull()
            ->and($schedule->last_error)->toBe(__('data-lens::data-lens.service_errors.no_allowed_recipients'))
            ->and($schedule->status)->toBe(ScheduleStatus::ERROR);
    });

    test('AbstractDataCollectionCast rejects arbitrary classes not extending the expected data class', function (string $class): void {
        $cast = new AbstractDataCollectionCast(FilterExpression::class);
        $method = new ReflectionMethod($cast, 'castCollectionItem');
        $dataClass = app(DataConfig::class)->getDataClass(FilterExpression::class);
        $context = CreationContextFactory::createFromConfig(FilterExpression::class)->get();

        $result = $method->invoke($cast, $dataClass, ['class' => $class, 'attributes' => []], $context);

        expect($result)->toBeInstanceOf(Uncastable::class);
    })->with([
        'a plain class' => [stdClass::class],
        'another data class' => [ApiSettingsData::class],
    ]);
});
