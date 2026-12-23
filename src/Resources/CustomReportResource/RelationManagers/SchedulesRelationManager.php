<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\RelationManagers;

use Exception;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Padmission\DataLens\Columns\Form\OccurrencesPreviewField;
use Padmission\DataLens\Data\RRuleConfigData;
use Padmission\DataLens\Enums\DayPosition;
use Padmission\DataLens\Enums\ExportFormat;
use Padmission\DataLens\Enums\Month;
use Padmission\DataLens\Enums\MonthlyPatternType;
use Padmission\DataLens\Enums\RecurrenceFrequency;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Enums\WeekDay;
use Padmission\DataLens\Jobs\GenerateAndSendReportJob;
use Padmission\DataLens\Services\OccurrenceService;
use Padmission\DataLens\Services\RRuleService;
use Padmission\DataLens\Services\TimezoneResolver;
use Padmission\DataLens\Support\SqlLike;
use Padmission\DataLens\Support\Utils;
use Throwable;

class SchedulesRelationManager extends RelationManager
{
    protected static string $relationship = 'schedules';

    protected static ?string $recordTitleAttribute = 'name';

    protected string $view = 'filament-panels::resources.relation-manager';

    protected $listeners = [
        'refresh' => '$refresh',
    ];

    protected const array APP_DEFAULT_VALUES = [
        'status' => ScheduleStatus::ACTIVE->value,
        'export_format' => ExportFormat::EXCEL->value,
    ];

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! Utils::getSchedulingEnabled() || (bool) $ownerRecord->getAttribute('is_draft')) {
            return false;
        }

        return Utils::userCanViewReport($ownerRecord) && Utils::scheduleModelAllows('viewAny');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make()
                    ->schema([
                        Tabs::make('schedule_tabs')
                            ->tabs([
                                Tab::make(__('data-lens::data-lens.schedules.basic_information'))
                                    ->icon('heroicon-o-information-circle')
                                    ->schema([
                                        $this->buildBasicInfoSection(),
                                    ]),
                                Tab::make(__('data-lens::data-lens.schedules.recurrence'))
                                    ->icon('heroicon-o-clock')
                                    ->schema([
                                        $this->buildRRuleField(),
                                        $this->buildFrequencySection(),

                                        // Frequency-specific options displayed conditionally
                                        $this->buildWeeklyOptionsSection(),
                                        $this->buildMonthlyOptionsSection(),
                                        $this->buildYearlyOptionsSection(),
                                    ]),
                                Tab::make(__('data-lens::data-lens.schedules.email_settings'))
                                    ->icon('heroicon-o-envelope')
                                    ->schema([
                                        $this->buildEmailConfigSection(),
                                    ]),
                            ])
                            ->columnSpan(9),

                        // Occurrence preview sidebar
                        Grid::make(1)
                            ->schema([
                                OccurrencesPreviewField::make('occurrence_preview')
                                    ->dehydrated(false)
                                    ->default(fn (Get $get): array => $this->getOccurrences($get, $get('rrule')))
                                    ->columnSpanFull(),
                            ])
                            ->columnSpan(3),
                    ])
                    ->columnSpanFull()
                    ->columns(12),
            ]);
    }

    /**
     * Define the table structure for listing schedules
     */
    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('data-lens::data-lens.fields.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('data-lens::data-lens.fields.status'))
                    ->badge()
                    ->color(fn (ScheduleStatus $state): string => $state?->color() ?? 'gray'),

                TextColumn::make('recurrence_description')
                    ->label(__('data-lens::data-lens.schedules.recurrence_description'))
                    ->wrap()
                    ->sortable(false)
                    ->searchable(query: fn (Builder $query, string $search): Builder => SqlLike::apply($query, 'rrule', '%' . SqlLike::escape($search) . '%')),

                TextColumn::make('recipients_count')
                    ->label(__('data-lens::data-lens.fields.recipients'))
                    ->counts('recipients')
                    ->searchable(false)
                    ->color('primary'),

                TextColumn::make('next_run_at')
                    ->label(__('data-lens::data-lens.fields.next_run'))
                    ->formatStateUsing(function ($state, $record): string {
                        if (! $state) {
                            return __('data-lens::data-lens.schedules.not_scheduled');
                        }

                        $localTime = $record->next_run_in_local_timezone;
                        $timezone = app(TimezoneResolver::class)
                            ->getEffectiveTimezone($record);

                        return $localTime->format('M j, Y g:i A') . ' (' . $timezone . ')';
                    })
                    ->sortable()
                    ->color('success'),

                TextColumn::make('last_run_at')
                    ->label(__('data-lens::data-lens.fields.last_run'))
                    ->formatStateUsing(function ($state, $record): string {
                        if (! $state) {
                            return __('data-lens::data-lens.schedules.never');
                        }

                        // Get the schedule's timezone and convert the UTC time to local time
                        $timezone = app(TimezoneResolver::class)
                            ->getEffectiveTimezone($record);

                        $localTime = $state->copy()->setTimezone($timezone);

                        return $localTime->format('M j, Y g:i A') . ' (' . $timezone . ')';
                    })
                    ->sortable()
                    ->toggleable()
                    ->toggledHiddenByDefault(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(ScheduleStatus::options()),
            ])
            ->headerActions([
                CreateAction::make()
                    ->modalWidth('7xl')
                    ->slideOver()
                    ->authorize(fn (): bool => Utils::canManageSchedules($this->getOwnerRecord()) && Utils::scheduleModelAllows('create'))
                    ->visible(fn (): bool => Utils::canManageSchedules($this->getOwnerRecord())),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('send_now')
                        ->label(__('data-lens::data-lens.schedules.run_now'))
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading(__('data-lens::data-lens.schedules.send_now_heading'))
                        ->modalDescription(__('data-lens::data-lens.schedules.send_now_description'))
                        ->modalSubmitActionLabel(__('data-lens::data-lens.schedules.send_report'))
                        ->schema([
                            TextInput::make('test_email')
                                ->label(__('data-lens::data-lens.schedules.send_to_email'))
                                ->email()
                                ->required()
                                ->rule(static fn (): callable => static function (string $attribute, mixed $value, callable $fail): void {
                                    if (! is_string($value) || ! Utils::isAllowedRecipientEmail($value)) {
                                        $fail('This recipient email domain is not allowed.');
                                    }
                                })
                                ->placeholder(__('data-lens::data-lens.schedules.test_email_placeholder'))
                                ->helperText(__('data-lens::data-lens.schedules.test_email_help'))
                                ->prefixIcon('heroicon-o-envelope'),
                        ])
                        ->action(function (array $data, $record): void {
                            abort_unless(Utils::canManageSchedules($this->getOwnerRecord()), 403);

                            try {
                                if (! $record->custom_report_id) {
                                    Notification::make()
                                        ->title(__('data-lens::data-lens.messages.error_occurred'))
                                        ->body(__('data-lens::data-lens.schedules.no_associated_report'))
                                        ->danger()
                                        ->send();

                                    return;
                                }

                                $rateLimitKey = 'data-lens:send-now:' . (auth()->id() ?? request()->ip()) . ':' . $record->getKey();
                                // Count first: the increment is atomic, so concurrent clicks cannot all pass a separate check.
                                if (RateLimiter::hit($rateLimitKey, 60) > 5) {
                                    Notification::make()
                                        ->title(__('data-lens::data-lens.messages.error_occurred'))
                                        ->body(__('data-lens::data-lens.schedules.failed_to_queue'))
                                        ->danger()
                                        ->send();

                                    return;
                                }

                                $history = $record->history()->create([
                                    'executed_at' => now(),
                                    'status' => ScheduleHistoryStatus::PENDING->value,
                                    'recipient_count' => 1,
                                    'metadata' => [
                                        'manual_send' => true,
                                        'initiated_by' => auth()->id(),
                                        'test_email' => $data['test_email'],
                                        'test_recipient_name' => __('data-lens::data-lens.schedules.test_recipient_default'),
                                    ],
                                ]);

                                GenerateAndSendReportJob::dispatch($record, $history);

                                Notification::make()
                                    ->title(__('data-lens::data-lens.schedules.report_queued'))
                                    ->body(__('data-lens::data-lens.schedules.report_queued_message', ['email' => $data['test_email']]))
                                    ->success()
                                    ->send();
                            } catch (Exception $e) {
                                report($e);

                                Notification::make()
                                    ->title(__('data-lens::data-lens.messages.error_occurred'))
                                    ->body(__('data-lens::data-lens.schedules.failed_to_queue'))
                                    ->danger()
                                    ->send();
                            }
                        })
                        ->visible(fn ($record): bool => $record->status === ScheduleStatus::ACTIVE
                            && Utils::canManageSchedules($this->getOwnerRecord())),
                    EditAction::make()
                        ->modalWidth('7xl')
                        ->slideOver()
                        ->authorize(fn (?Model $record = null): bool => Utils::canManageSchedules($this->getOwnerRecord()) && $record instanceof Model && Utils::scheduleModelAllows('update', $record))
                        ->visible(fn (): bool => Utils::canManageSchedules($this->getOwnerRecord())),
                    DeleteAction::make()
                        ->authorize(fn (?Model $record = null): bool => Utils::canManageSchedules($this->getOwnerRecord()) && $record instanceof Model && Utils::scheduleModelAllows('delete', $record))
                        ->visible(fn (): bool => Utils::canManageSchedules($this->getOwnerRecord())),
                ]),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->authorize(fn (): bool => Utils::canManageSchedules($this->getOwnerRecord()) && Utils::scheduleModelAllows('deleteAny'))
                    ->visible(fn (): bool => Utils::canManageSchedules($this->getOwnerRecord())),
            ])
            ->defaultSort('next_run_at');
    }

    /**
     * Build the basic information section
     */
    private function buildBasicInfoSection(): Grid
    {
        return Grid::make(2)
            ->schema([
                TextInput::make('name')
                    ->label(__('data-lens::data-lens.schedules.schedule_name'))
                    ->placeholder(__('data-lens::data-lens.schedules.schedule_name_placeholder'))
                    ->helperText(__('data-lens::data-lens.schedules.schedule_name_help'))
                    ->maxLength(255)
                    ->columnSpan(2)
                    ->required(),

                Grid::make(2)
                    ->schema([
                        Select::make('status')
                            ->label(__('data-lens::data-lens.fields.status'))
                            ->options(ScheduleStatus::selectableOptions())
                            ->default(self::APP_DEFAULT_VALUES['status'])
                            ->required()
                            ->helperText(__('data-lens::data-lens.schedules.status_help'))
                            ->prefixIcon('heroicon-o-power'),

                        Select::make('export_format')
                            ->label(__('data-lens::data-lens.schedules.export_format'))
                            ->options(ExportFormat::options())
                            ->default(self::APP_DEFAULT_VALUES['export_format'])
                            ->required()
                            ->helperText(__('data-lens::data-lens.schedules.export_format_help'))
                            ->prefixIcon('heroicon-o-document-arrow-down'),
                    ]),

                Select::make('timezone')
                    ->label(__('data-lens::data-lens.fields.timezone'))
                    ->options(collect(timezone_identifiers_list())->mapWithKeys(fn ($tz): array => [$tz => $tz]))
                    ->default(config('data-lens.timezone.default', config('app.timezone')))
                    ->searchable()
                    ->required()
                    ->helperText(__('data-lens::data-lens.schedules.timezone_help'))
                    ->prefixIcon('heroicon-o-globe-americas')
                    ->columnSpan(2)
                    ->rules($this->getTimezoneValidationRules(...))
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),
            ]);
    }

    private function getTimezoneValidationRules(): array
    {
        return [
            'timezone',
            'string',
            function ($attribute, $value, $fail): void {
                if (! in_array($value, timezone_identifiers_list(), true)) {
                    $fail(__('data-lens::data-lens.validation.invalid_timezone'));
                }
            },
        ];
    }

    protected function getDefaultRRule(): string
    {
        /** @var RRuleService $rruleService */
        $rruleService = app(RRuleService::class);

        $config = new RRuleConfigData(
            frequency: RecurrenceFrequency::WEEKLY,
            interval: RRuleConfigData::DEFAULT_INTERVAL,
            startDate: now()->today(),
            byDay: RRuleConfigData::getDefaultWeeklyDays()
        );

        return $rruleService->buildRRule($config);
    }

    /**
     * Build the hidden field that stores the RRULE
     */
    private function buildRRuleField(): Hidden
    {
        return Hidden::make('rrule')
            ->default($this->getDefaultRRule(...))
            ->dehydrateStateUsing(function (Get $get, mixed $state, ?Model $record): string {
                // Every recurrence field rewrites this hidden value, so a value equal to the stored rule means
                // the user left the recurrence alone; keep it rather than lose COUNT or ordinal BYDAY in a rebuild.
                $storedRRule = $record?->getRawOriginal('rrule');
                if (is_string($storedRRule) && $state === $storedRRule) {
                    return $storedRRule;
                }

                return $this->buildRRuleFromFormState($get) ?? $this->getDefaultRRule();
            })
            ->afterStateHydrated(function (Get $get, Set $set, $state): void {
                if (! is_string($state) || $state === '') {
                    // If no RRULE is set, generate default based on current frequency
                    $this->initializeDefaultRRule($set, $get);

                    return;
                }

                // Parse the persisted RRULE and update the UI fields
                /** @var RRuleService $rruleService */
                $rruleService = app(RRuleService::class);

                try {
                    $config = $rruleService->parseRRule($state);
                } catch (Throwable) {
                    try {
                        $config = $rruleService->parseRecurrencePattern($state);
                    } catch (Throwable) {
                        $this->initializeDefaultRRule($set, $get);

                        // The stored rule can't be shown (for example an interval above the
                        // current cap). Clearing the required start date makes the user review
                        // the recurrence instead of saving the default over it unnoticed.
                        $set('start_date', null);

                        return;
                    }

                    // The stored start date is what made the rule unreadable, so the user must choose a new one.
                    $set('start_date', null);
                }

                $set('recurrence_frequency', $config->frequency->value);
                $set('recurrence_interval', $config->interval);
                $set('occurrence_preview', $this->getOccurrences($get, $state));

                // Set frequency-specific fields
                $this->hydrateFrequencySpecificFields($set, $config);

                $this->dispatchOccurrencesPreview($get, $state);
            });
    }

    /**
     * Build the frequency configuration section
     */
    private function buildFrequencySection(): Grid
    {
        return Grid::make(2)
            ->schema([
                Select::make('recurrence_frequency')
                    ->label(__('data-lens::data-lens.schedules.frequency'))
                    ->options(collect(RecurrenceFrequency::cases())
                        ->mapWithKeys(fn (RecurrenceFrequency $type): array => [
                            $type->value => $type->getLabel(),
                        ]))
                    ->default(RecurrenceFrequency::WEEKLY->value)
                    ->live()
                    ->afterStateUpdated(function (Set $set, $state): void {
                        // Update interval to 1 on frequency change
                        $set('recurrence_interval', RRuleConfigData::DEFAULT_INTERVAL);

                        // Set frequency-specific defaults
                        $this->setDefaultsForFrequency($set, $state);

                        // Update the RRULE whenever frequency changes
                        $this->updateRRule($set, $state);
                    })
                    ->dehydrated(false)
                    ->required()
                    ->prefixIcon('heroicon-o-clock'),

                TextInput::make('recurrence_interval')
                    ->label(__('data-lens::data-lens.schedules.interval'))
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(100)
                    ->default(RRuleConfigData::DEFAULT_INTERVAL)
                    ->required()
                    ->helperText(fn (Get $get): string => $this->getIntervalHelperText($get('recurrence_frequency')))
                    ->live()
                    ->dehydrated(false)
                    ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),

                Grid::make(3)
                    ->columnSpanFull()
                    ->schema([
                        DatePicker::make('start_date')
                            ->live()
                            ->label(__('data-lens::data-lens.fields.start_date'))
                            ->default(now()->toDateString())
                            ->afterStateHydrated(function (Set $set, mixed $state): void {
                                if (filled($state) && now()->parse($state)->year < 1970) {
                                    $set('start_date', null);
                                }
                            })
                            ->minDate(function ($record): string {
                                // For existing records, allow past start dates down to a safe floor
                                if ($record) {
                                    return '1970-01-01';
                                }

                                // For new schedules, start dates must be today or later
                                return now()->toDateString();
                            })
                            ->rules(['date', 'after_or_equal:1970-01-01'])
                            ->required()
                            ->helperText(__('data-lens::data-lens.schedules.start_date_help'))
                            ->prefixIcon('heroicon-o-calendar')
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                $startDate = $get('start_date');
                                $endDate = $get('end_date');

                                if (! empty($endDate) && $startDate > $endDate) {
                                    $set('end_date', null);
                                }

                                $this->updateRRule($set, $get('recurrence_frequency'));
                            }),

                        DatePicker::make('end_date')
                            ->live()
                            ->label(__('data-lens::data-lens.fields.end_date'))
                            ->minDate(fn (Get $get): mixed => $get('start_date'))
                            ->helperText(__('data-lens::data-lens.schedules.end_date_help_empty'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),

                        TimePicker::make('time')
                            ->live()
                            ->label(__('data-lens::data-lens.fields.time'))
                            ->seconds(false)
                            ->default(RRuleConfigData::DEFAULT_TIME)
                            ->required()
                            ->helperText(__('data-lens::data-lens.schedules.time_help'))
                            ->prefixIcon('heroicon-o-clock')
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),
                    ]),
            ]);
    }

    /**
     * Build the weekly options section
     */
    private function buildWeeklyOptionsSection(): Grid
    {
        return Grid::make(1)
            ->schema([
                Placeholder::make('weekly_description')
                    ->content(__('data-lens::data-lens.schedules.weekly_description'))
                    ->columnSpanFull(),

                CheckboxList::make('recurrence_weekly_days')
                    ->label(__('data-lens::data-lens.schedules.days_of_week'))
                    ->options(WeekDay::options())
                    ->default(RRuleConfigData::getDefaultWeeklyDays())
                    ->columns([
                        'default' => 7,
                        'sm' => 3,
                        'lg' => 7,
                    ])
                    ->live()
                    ->dehydrated(false)
                    ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency')))
                    ->visible(fn (Get $get): bool => $get('recurrence_frequency') === RecurrenceFrequency::WEEKLY->value),
            ])
            ->visible(fn (Get $get): bool => $get('recurrence_frequency') === RecurrenceFrequency::WEEKLY->value);
    }

    /**
     * Build the monthly options section
     */
    private function buildMonthlyOptionsSection(): Grid
    {
        $monthlyDefaults = RRuleConfigData::getDefaultMonthlyConfig();

        return Grid::make()
            ->schema([
                Select::make('recurrence_monthly_type')
                    ->label(__('data-lens::data-lens.schedules.monthly_pattern'))
                    ->options([
                        MonthlyPatternType::DATE->value => MonthlyPatternType::DATE->label(),
                        MonthlyPatternType::DAY->value => MonthlyPatternType::DAY->label(),
                    ])
                    ->default($monthlyDefaults['type'])
                    ->live()
                    ->dehydrated(false)
                    ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency')))
                    ->columnSpanFull(),

                // Monthly by date options
                Grid::make()
                    ->schema([
                        CheckboxList::make('recurrence_monthly_days')
                            ->label(__('data-lens::data-lens.schedules.days_of_month'))
                            ->options(collect(range(1, 31))
                                ->mapWithKeys(fn ($day): array => [$day => $day]))
                            ->default($monthlyDefaults['days'])
                            ->columns([
                                'default' => 7,
                                'sm' => 4,
                                'lg' => 7,
                            ])
                            ->columnSpanFull()
                            ->live()
                            ->dehydrated(false)
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),
                    ])
                    ->visible(fn (Get $get): bool => $get('recurrence_frequency') === RecurrenceFrequency::MONTHLY->value &&
                        $get('recurrence_monthly_type') === MonthlyPatternType::DATE->value),

                // Monthly by day position options
                Grid::make(2)
                    ->schema([
                        Select::make('recurrence_monthly_position')
                            ->label(__('data-lens::data-lens.schedules.position'))
                            ->options(collect(DayPosition::cases())
                                ->mapWithKeys(fn (DayPosition $pos): array => [
                                    $pos->value => $pos->label(),
                                ]))
                            ->dehydrated(false)
                            ->default($monthlyDefaults['position'])
                            ->live()
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),

                        Select::make('recurrence_monthly_day')
                            ->label(__('data-lens::data-lens.schedules.day_label'))
                            ->options(WeekDay::options())
                            ->default($monthlyDefaults['day'])
                            ->live()
                            ->dehydrated(false)
                            ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),
                    ])->visible(fn (Get $get): bool => $get('recurrence_frequency') === RecurrenceFrequency::MONTHLY->value &&
                        $get('recurrence_monthly_type') === MonthlyPatternType::DAY->value),

            ])
            ->visible(fn (Get $get): bool => $get('recurrence_frequency') === RecurrenceFrequency::MONTHLY->value);
    }

    /**
     * Build the yearly options section
     */
    private function buildYearlyOptionsSection(): Grid
    {
        $yearlyDefaults = RRuleConfigData::getDefaultYearlyConfig();

        return Grid::make(2)
            ->schema([
                Fieldset::make(__('data-lens::data-lens.schedules.months'))->schema([
                    CheckboxList::make('recurrence_yearly_months')
                        ->label('')
                        ->options(Month::options())
                        ->default($yearlyDefaults['months'])
                        ->columns(3)
                        ->columnSpanFull()
                        ->live()
                        ->dehydrated(false)
                        ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),
                ])->columnSpan(1),

                Fieldset::make(__('data-lens::data-lens.schedules.days'))->schema([
                    CheckboxList::make('recurrence_yearly_days')
                        ->label('')
                        ->options(collect(range(1, 31))
                            ->mapWithKeys(fn ($day): array => [$day => $day]))
                        ->default($yearlyDefaults['days'])
                        ->live()
                        ->columns(6)
                        ->columnSpanFull()
                        ->dehydrated(false)
                        ->afterStateUpdated(fn (Get $get, Set $set) => $this->updateRRule($set, $get('recurrence_frequency'))),
                ])->columnSpan(1),
            ])
            ->visible(fn (Get $get): bool => $get('recurrence_frequency') === RecurrenceFrequency::YEARLY->value);
    }

    /**
     * Build the email configuration section
     */
    private function buildEmailConfigSection(): Grid
    {
        return Grid::make()
            ->schema([
                TextInput::make('email_subject')
                    ->label(__('data-lens::data-lens.schedules.email_subject'))
                    ->placeholder(__('data-lens::data-lens.schedules.email_subject_placeholder'))
                    ->helperText(__('data-lens::data-lens.schedules.email_subject_help'))
                    ->prefixIcon('heroicon-o-chat-bubble-bottom-center-text')
                    ->maxLength(255)
                    ->columnSpan(2),

                Textarea::make('email_body')
                    ->label(__('data-lens::data-lens.schedules.email_body'))
                    ->placeholder(__('data-lens::data-lens.schedules.email_body_placeholder'))
                    ->helperText(__('data-lens::data-lens.schedules.email_body_help'))
                    ->rows(3)
                    ->columnSpan(2),

                Repeater::make('recipients')
                    ->label(null)
                    ->relationship()
                    ->schema([
                        TextInput::make('email')
                            ->label(__('data-lens::data-lens.schedules.recipient_email'))
                            ->email()
                            ->required()
                            ->rule(static fn (): callable => static function (string $attribute, mixed $value, callable $fail): void {
                                if (! is_string($value) || ! Utils::isAllowedRecipientEmail($value)) {
                                    $fail('This recipient email domain is not allowed.');
                                }
                            })
                            ->prefixIcon('heroicon-o-envelope'),

                        TextInput::make('name')
                            ->label(__('data-lens::data-lens.schedules.recipient_name'))
                            ->placeholder(__('data-lens::data-lens.placeholders.optional'))
                            ->prefixIcon('heroicon-o-user'),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->defaultItems(1)
                    ->collapsible()
                    ->itemLabel(fn (array $state): ?string => $state['email'] ?? null)
                    ->reorderable(false)
                    ->maxItems(config('data-lens.scheduling.max_recipients_per_schedule', 50)),
            ]);
    }

    /**
     * Get the helper text for the interval field based on frequency
     */
    private function getIntervalHelperText(?string $frequencyValue): string
    {
        if ($frequencyValue === null) {
            return __('data-lens::data-lens.schedules.interval_every_x_periods');
        }

        $freq = RecurrenceFrequency::tryFrom($frequencyValue);

        return match ($freq) {
            RecurrenceFrequency::DAILY => __('data-lens::data-lens.schedules.interval_every_x_days'),
            RecurrenceFrequency::WEEKLY => __('data-lens::data-lens.schedules.interval_every_x_weeks'),
            RecurrenceFrequency::MONTHLY => __('data-lens::data-lens.schedules.interval_every_x_months'),
            RecurrenceFrequency::YEARLY => __('data-lens::data-lens.schedules.interval_every_x_years'),
            default => __('data-lens::data-lens.schedules.interval_every_x_periods'),
        };
    }

    /**
     * Set default values for frequency-specific fields
     */
    private function setDefaultsForFrequency(Set $set, ?string $frequencyValue): void
    {
        if ($frequencyValue === RecurrenceFrequency::WEEKLY->value) {
            $set('recurrence_weekly_days', RRuleConfigData::getDefaultWeeklyDays());
        } elseif ($frequencyValue === RecurrenceFrequency::MONTHLY->value) {
            $monthlyDefaults = RRuleConfigData::getDefaultMonthlyConfig();
            $set('recurrence_monthly_type', $monthlyDefaults['type']);
            $set('recurrence_monthly_days', $monthlyDefaults['days']);
        } elseif ($frequencyValue === RecurrenceFrequency::YEARLY->value) {
            $yearlyDefaults = RRuleConfigData::getDefaultYearlyConfig();
            $set('recurrence_yearly_months', $yearlyDefaults['months']);
            $set('recurrence_yearly_days', $yearlyDefaults['days']);
        }
    }

    /**
     * Hydrate form fields from RRuleConfigData
     */
    private function hydrateFrequencySpecificFields(Set $set, RRuleConfigData $config): void
    {
        if ($config->frequency === RecurrenceFrequency::WEEKLY && $config->byDay) {
            $set('recurrence_weekly_days', $config->byDay);
        } elseif ($config->frequency === RecurrenceFrequency::MONTHLY) {
            if ($config->byMonthDay !== null && $config->byMonthDay !== []) {
                $set('recurrence_monthly_type', MonthlyPatternType::DATE->value);
                $set('recurrence_monthly_days', $config->byMonthDay);
            } elseif ($config->byDay && $config->bySetPos) {
                $set('recurrence_monthly_type', MonthlyPatternType::DAY->value);
                $set('recurrence_monthly_position', $config->bySetPos[0] ?? DayPosition::FIRST->value);
                $set('recurrence_monthly_day', $config->byDay[0] ?? WeekDay::MONDAY->value);
            }
        } elseif ($config->frequency === RecurrenceFrequency::YEARLY) {
            $set('recurrence_yearly_months', $config->byMonth);
            $set('recurrence_yearly_days', $config->byMonthDay);
        }
    }

    /**
     * Dispatch update to occurrences preview component
     */
    private function dispatchOccurrencesPreview(Get $get, string $rrule): void
    {
        $this->dispatch('update-occurrences-preview', occurrences: $this->getOccurrences($get, $rrule));
    }

    private function getOccurrences(Get $get, string $rrule): array
    {
        $time = $get('time') ?: RRuleConfigData::DEFAULT_TIME;
        $timezone = $get('timezone') ?: config('data-lens.timezone.default', config('app.timezone'));

        /** @var OccurrenceService $occurrenceService */
        $occurrenceService = app(OccurrenceService::class);

        return $occurrenceService->getOccurrencesPreview($time, $rrule, 5, $timezone);
    }

    /**
     * Update the RRULE field based on the form state
     */
    private function updateRRule(Set $set, $frequencyValue): void
    {
        $set('rrule', function (Get $get) use ($frequencyValue): ?string {
            $rrule = $this->buildRRuleFromFormState($get, $frequencyValue);
            if ($rrule !== null) {
                $this->dispatchOccurrencesPreview($get, $rrule);
            }

            return $rrule;
        });
    }

    private function buildRRuleFromFormState(Get $get, mixed $frequencyValue = null): ?string
    {
        $frequencyValue ??= $get('recurrence_frequency');
        if (! is_string($frequencyValue) || $frequencyValue === '') {
            return null;
        }

        $frequency = RecurrenceFrequency::tryFrom($frequencyValue);
        if (! $frequency instanceof RecurrenceFrequency) {
            return null;
        }

        /** @var RRuleService $rruleService */
        $rruleService = app(RRuleService::class);

        $interval = max(1, min(100, (int) $get('recurrence_interval')));

        // Use the configured start date to create the rule, but ensure it's not null
        $startDate = $get('start_date') ? now()->parse($get('start_date')) : now()->today();

        // Preserve the actual start date for the rule
        $config = new RRuleConfigData(
            frequency: $frequency,
            interval: $interval,
            startDate: $startDate,
            endDate: $get('end_date') ? now()->parse($get('end_date')) : null,
        );

        // Add frequency-specific settings
        $this->addFrequencySpecificSettings($get, $config, $frequency);

        return $rruleService->buildRRule($config);
    }

    /**
     * Add frequency-specific settings to RRuleConfigData
     *
     * @param  Get  $get  The form state accessor
     * @param  RRuleConfigData  $config  The config to modify
     * @param  RecurrenceFrequency  $frequency  The frequency type
     */
    private function addFrequencySpecificSettings(Get $get, RRuleConfigData $config, RecurrenceFrequency $frequency): void
    {
        switch ($frequency) {
            case RecurrenceFrequency::WEEKLY:
                $config->byDay = $get('recurrence_weekly_days') ?: RRuleConfigData::getDefaultWeeklyDays();

                break;

            case RecurrenceFrequency::MONTHLY:
                $monthlyType = $get('recurrence_monthly_type') ?: MonthlyPatternType::DATE->value;
                if ($monthlyType === MonthlyPatternType::DATE->value) {
                    $config->byMonthDay = $get('recurrence_monthly_days') ?: RRuleConfigData::getDefaultMonthlyDays();
                } else {
                    $config->byDay = [$get('recurrence_monthly_day') ?: RRuleConfigData::getDefaultMonthlyDay()];
                    $config->bySetPos = [(int) ($get('recurrence_monthly_position') ?: DayPosition::FIRST->value)];
                }

                break;

            case RecurrenceFrequency::YEARLY:
                $config->byMonth = $get('recurrence_yearly_months') ?: RRuleConfigData::getDefaultYearlyMonths();
                $config->byMonthDay = $get('recurrence_yearly_days') ?: RRuleConfigData::getDefaultYearlyDays();

                break;
        }
    }

    /**
     * Initialize default RRULE value based on current form state
     *
     * @param  Set  $set  The form state setter
     * @param  Get  $get  The form state accessor
     */
    private function initializeDefaultRRule(Set $set, Get $get): void
    {
        // Default to weekly recurrence if not specified
        $frequency = RecurrenceFrequency::tryFrom(
            $get('recurrence_frequency') ?? RecurrenceFrequency::WEEKLY->value
        ) ?? RecurrenceFrequency::WEEKLY;

        /** @var RRuleService $rruleService */
        $rruleService = app(RRuleService::class);

        $config = new RRuleConfigData(
            frequency: $frequency,
            interval: (int) ($get('recurrence_interval') ?? RRuleConfigData::DEFAULT_INTERVAL),
            startDate: $get('start_date') ? now()->parse($get('start_date')) : now()->today(),
        );

        // Add frequency-specific settings
        $this->addFrequencySpecificSettings($get, $config, $frequency);

        $rrule = $rruleService->buildRRule($config);
        $set('rrule', $rrule);

        // Also set all the form fields to match the defaults
        $set('recurrence_frequency', $frequency->value);
        $set('recurrence_interval', $config->interval);
        $this->hydrateFrequencySpecificFields($set, $config);

        $this->dispatchOccurrencesPreview($get, $rrule);
    }
}
