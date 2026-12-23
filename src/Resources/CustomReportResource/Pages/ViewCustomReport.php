<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\NotADraft;
use Padmission\DataLens\Builder\OriginalChangedSinceCopy;
use Padmission\DataLens\Builder\ReportImpact;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\Builder\SummaryDependencyBroken;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Filters\TableRepeater\Utils\FilterTextRepresentation;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Resources\CustomReportResource\Components\ApiAccessComponent;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManagerWithFilters;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Resources\CustomReportResource\Schemas\SummaryForm;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\WidgetService;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Support\Utils;
use Throwable;

class ViewCustomReport extends ViewRecord
{
    protected static string $resource = CustomReportResource::class;

    public function form(Schema $schema): Schema
    {
        return static::getResource()::form($schema);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (isset($data['settings']['api']) && is_array($data['settings']['api'])) {
            unset($data['settings']['api']['api_key']);
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        $actions = [
            $this->publishDraftAction(),
            $this->discardDraftAction(),
        ];

        if (Utils::canManageSchedules($this->getRecord())) {
            $actions[] = Action::make('schedules')
                ->color('gray')
                ->label(__('data-lens::data-lens.schedules.schedules'))
                ->icon('heroicon-o-clock')
                ->url(fn (): string => $this->getResource()::getUrl('schedules', ['record' => $this->getRecord()]));
        }

        $actions[] = ActionGroup::make([
            Action::make('addSummaryTable')
                ->slideOver()
                ->label(__('data-lens::data-lens.summaries.actions.add_summary'))
                ->icon('heroicon-o-table-cells')
                ->modalHeading(__('data-lens::data-lens.summaries.actions.create_summary_table'))
                ->modalDescription(__('data-lens::data-lens.summaries.actions.create_summary_description'))
                ->modalWidth('3xl')
                ->schema($this->getSummaryTableForm())
                ->action(function (array $data): void {
                    $this->createSummaryTable($data);
                })
                ->authorize(fn (): bool => Utils::canCreateSummary($this->getRecord())),
            EditAction::make()
                ->slideOver()
                ->modalHeading(__('data-lens::data-lens.actions.edit') . ' ' . __('data-lens::data-lens.resource.label'))
                ->modalWidth('7xl')
                ->modalDescription(__('data-lens::data-lens.messages.edit_report_description'))
                ->fillForm(function (Model $record): array {
                    $data = $record->toArray();

                    // Never send the stored API key hash into Livewire form state
                    if (isset($data['settings']['api']) && is_array($data['settings']['api'])) {
                        unset($data['settings']['api']['api_key']);
                    }

                    // Override columns with raw data for form compatibility
                    $rawColumns = $record->getRawOriginal('columns');
                    if ($rawColumns) {
                        $data['columns'] = json_decode($rawColumns, true) ?: [];
                    } else {
                        $data['columns'] = [];
                    }

                    return $data;
                })
                ->action(function (array $data, HasActions $livewire, Model $record): void {
                    if (filled($data['filters'])) {
                        $data['filters'] = $this->normalizeFilterGroupData($data['filters']);
                    }

                    $data = ApiAccessComponent::preserveExistingApiKey($data, $record);

                    $record->update($data);
                })
                ->after(function (): void {
                    $this->dispatch('refresh');
                    $this->dispatch('report-data-updated', reportId: $this->getRecord()->id);
                }),
            CustomReportResource::removeFromListAction()
                ->successRedirectUrl(fn (): string => $this->getResource()::getUrl('index')),
            DeleteAction::make()
                ->hidden(fn (): bool => (bool) $this->report()->getAttribute('is_draft')),
        ])
            ->label('Actions')
            ->icon('heroicon-m-ellipsis-vertical')
            ->button();

        return $actions;
    }

    protected function hasInfolist(): bool
    {
        return Utils::shouldShowReportInfoSection();
    }

    public function content(Schema $schema): Schema
    {
        if ($this->hasCombinedRelationManagerTabsWithContent()) {
            return $schema->components([
                $this->draftStrip(),
                $this->getRelationManagersContentComponent(),
            ]);
        }

        return $schema->components([
            $this->draftStrip(),
            ...(Utils::shouldShowReportInfoSection() ? [$this->getInfolistContentComponent()] : []),
            $this->getRelationManagersContentComponent(),
        ]);
    }

    protected function draftStrip(): Callout
    {
        return Callout::make(fn (): string => $this->hasOriginal()
            ? __('data-lens::data-lens.builder.strip.working_copy_heading', ['name' => $this->originalReport()?->getAttribute('name')])
            : __('data-lens::data-lens.builder.strip.draft_heading'))
            ->description(__('data-lens::data-lens.builder.strip.description'))
            ->info()
            ->key('draftStrip')
            ->visible(fn (): bool => (bool) $this->report()->getAttribute('is_draft'));
    }

    protected function report(): CustomReport
    {
        /** @var CustomReport */
        return $this->getRecord();
    }

    protected function originalReport(): ?CustomReport
    {
        /** @var ?CustomReport */
        return $this->report()->getRelationValue('original');
    }

    protected function hasOriginal(): bool
    {
        return $this->report()->isWorkingCopy() && $this->originalReport() instanceof CustomReport;
    }

    protected function isOwnDraft(): bool
    {
        $record = $this->report();

        return (bool) $record->getAttribute('is_draft')
            && (string) $record->getAttribute('creator_id') === (string) auth()->id();
    }

    protected function savesOverOriginal(): bool
    {
        $original = $this->originalReport();

        return $original instanceof CustomReport
            && (string) $original->getAttribute('creator_id') === (string) auth()->id();
    }

    protected function publishDraftAction(): Action
    {
        return Action::make('publishDraft')
            ->label(fn (): string => $this->publishDraftLabel())
            ->icon('heroicon-o-check')
            ->visible(fn (): bool => $this->isOwnDraft())
            ->requiresConfirmation(fn (): bool => $this->hasOriginal())
            ->modalHeading(fn (): string => $this->savesOverOriginal()
                ? __('data-lens::data-lens.builder.actions.save_changes_heading', ['name' => $this->originalReport()?->getAttribute('name')])
                : $this->publishDraftLabel())
            ->modalDescription(fn (): ?string => match (true) {
                ! $this->hasOriginal() => null,
                $this->savesOverOriginal() => __('data-lens::data-lens.builder.actions.save_changes_description', ['name' => $this->originalReport()?->getAttribute('name')]),
                default => __('data-lens::data-lens.builder.actions.save_as_my_copy_description', [
                    'name' => __('data-lens::data-lens.builder.copy_of', ['name' => $this->originalReport()?->getAttribute('name')]),
                ]),
            })
            ->fillForm(fn (): array => ['name' => $this->report()->getAttribute('name')])
            ->schema(fn (): array => $this->publishDraftSchema())
            ->action(function (array $data, Action $action): void {
                if ($this->savesOverOriginal() && ! Utils::checkPolicyOrAllow('update', $this->originalReport())) {
                    if (! $this->userMayCreateReports()) {
                        Notification::make()
                            ->title(__('data-lens::data-lens.builder.errors.cannot_update_or_create', ['name' => $this->originalReport()?->getAttribute('name')]))
                            ->danger()
                            ->send();

                        $action->halt();
                    }

                    $this->replaceMountedAction('saveAsNewReport', [
                        'reason' => __('data-lens::data-lens.builder.errors.cannot_update_original', ['name' => $this->originalReport()?->getAttribute('name')]),
                        'summaryBroken' => false,
                    ]);

                    $action->halt();

                    return;
                }

                if (! $this->savesOverOriginal()) {
                    $this->haltUnlessUserMayCreateReports($action);
                }

                try {
                    $saved = app(ReportWriter::class)->publish($this->report(), auth()->user(), $data['name'] ?? null);
                } catch (SummaryDependencyBroken | AuthorizationException | OriginalChangedSinceCopy $exception) {
                    $this->replaceMountedAction('saveAsNewReport', [
                        'reason' => $exception->getMessage(),
                        'summaryBroken' => $exception instanceof SummaryDependencyBroken,
                    ]);

                    $action->halt();

                    return;
                } catch (NotADraft | ModelNotFoundException | InvalidReportDefinition $exception) {
                    $this->failDraftAction($exception, $action);
                }

                $this->redirectToSavedReport($saved);
            });
    }

    protected function publishDraftLabel(): string
    {
        return match (true) {
            ! $this->hasOriginal() => __('data-lens::data-lens.builder.actions.save_report'),
            $this->savesOverOriginal() => __('data-lens::data-lens.builder.actions.save_changes'),
            default => __('data-lens::data-lens.builder.actions.save_as_my_copy'),
        };
    }

    /**
     * @return array<int, mixed>
     */
    protected function publishDraftSchema(): array
    {
        if (! $this->hasOriginal()) {
            return [$this->nameInput()];
        }

        if (! $this->savesOverOriginal()) {
            return [];
        }

        $impact = app(ReportWriter::class)->impactOf($this->originalReport());
        $lines = $this->impactLines($impact);

        if ($lines === []) {
            return [];
        }

        return [
            ...($impact->affectsOthers() ? [Text::make(__('data-lens::data-lens.builder.impact.intro'))] : []),
            UnorderedList::make($lines),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function impactLines(ReportImpact $impact): array
    {
        $original = $this->originalReport();
        $keptIds = $this->report()->summaries()->pluck('source_summary_id')->filter();
        $deletedSummaries = $original->summaries()->whereNotIn('id', $keptIds)->pluck('name');

        $lines = [];

        if ($impact->sharedUsers > 0) {
            $lines[] = trans_choice('data-lens::data-lens.builder.impact.shared_users', $impact->sharedUsers);
        }

        if ($impact->schedules > 0) {
            $lines[] = trans_choice('data-lens::data-lens.builder.impact.schedules', $impact->schedules);
        }

        if ($impact->dashboardWidgets > 0) {
            $lines[] = trans_choice('data-lens::data-lens.builder.impact.dashboard_widgets', $impact->dashboardWidgets);
        }

        $updatedSummaries = $impact->summaries - $deletedSummaries->count();

        if ($updatedSummaries > 0) {
            $lines[] = trans_choice('data-lens::data-lens.builder.impact.summaries_updated', $updatedSummaries);
        }

        if ($impact->apiEnabled) {
            $lines[] = __('data-lens::data-lens.builder.impact.api');
        }

        foreach ($deletedSummaries as $name) {
            $lines[] = __('data-lens::data-lens.builder.impact.deletes_summary', ['name' => $name]);
        }

        return $lines;
    }

    protected function nameInput(): TextInput
    {
        return TextInput::make('name')
            ->label(__('data-lens::data-lens.fields.name'))
            ->required()
            ->maxLength(255);
    }

    public function saveAsNewReportAction(): Action
    {
        return Action::make('saveAsNewReport')
            ->label(__('data-lens::data-lens.builder.actions.save_as_new_report'))
            ->modalHeading(__('data-lens::data-lens.builder.actions.save_as_new_report'))
            ->modalDescription(fn (array $arguments): ?string => $arguments['reason'] ?? null)
            ->modalSubmitActionLabel(__('data-lens::data-lens.builder.actions.save_as_new_report'))
            ->modalCancelActionLabel(fn (array $arguments): string => ($arguments['summaryBroken'] ?? false)
                ? __('data-lens::data-lens.builder.actions.fix_summary')
                : __('data-lens::data-lens.builder.actions.cancel'))
            ->visible(fn (): bool => $this->isOwnDraft())
            ->fillForm(fn (): array => [
                'name' => __('data-lens::data-lens.builder.copy_of', [
                    'name' => $this->originalReport()?->getAttribute('name') ?? $this->report()->getAttribute('name'),
                ]),
            ])
            ->schema([$this->nameInput()])
            ->action(function (array $data, Action $action): void {
                $this->haltUnlessUserMayCreateReports($action);

                try {
                    $saved = app(ReportWriter::class)->publishAsNew($this->report(), auth()->user(), $data['name']);
                } catch (NotADraft | ModelNotFoundException | InvalidReportDefinition | AuthorizationException $exception) {
                    $this->failDraftAction($exception, $action);
                }

                $this->redirectToSavedReport($saved);
            });
    }

    protected function discardDraftAction(): Action
    {
        return Action::make('discardDraft')
            ->label(__('data-lens::data-lens.builder.actions.discard'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => $this->isOwnDraft())
            ->requiresConfirmation()
            ->modalDescription(__('data-lens::data-lens.builder.actions.discard_description'))
            ->action(function (Action $action): void {
                $original = $this->originalReport();

                try {
                    app(ReportWriter::class)->discard($this->report(), auth()->user());
                } catch (NotADraft | ModelNotFoundException | InvalidReportDefinition | AuthorizationException $exception) {
                    $this->failDraftAction($exception, $action);
                }

                $this->redirect(! $original instanceof CustomReport || ! $original->isAccessibleBy(auth()->user())
                    ? $this->getResource()::getUrl('index')
                    : $this->getResource()::getUrl('view', ['record' => $original]));
            });
    }

    protected function userMayCreateReports(): bool
    {
        return Utils::checkPolicyOrAllow('create', DataLens::newCustomReportModel());
    }

    protected function haltUnlessUserMayCreateReports(Action $action): void
    {
        if ($this->userMayCreateReports()) {
            return;
        }

        Notification::make()
            ->title(__('data-lens::data-lens.builder.errors.cannot_create'))
            ->danger()
            ->send();

        $action->halt();
    }

    protected function failDraftAction(Throwable $exception, Action $action): never
    {
        $isGone = $exception instanceof NotADraft || $exception instanceof ModelNotFoundException;

        Notification::make()
            ->title($isGone ? __('data-lens::data-lens.builder.errors.draft_unavailable') : $exception->getMessage())
            ->danger()
            ->send();

        if ($isGone) {
            $this->redirect($exception instanceof NotADraft
                ? $this->getResource()::getUrl('view', ['record' => $this->report()])
                : $this->getResource()::getUrl('index'));
        }

        $action->halt();
    }

    protected function redirectToSavedReport(CustomReport $report): void
    {
        Notification::make()
            ->title(__('data-lens::data-lens.builder.notifications.saved'))
            ->success()
            ->send();

        $this->redirect($this->getResource()::getUrl('view', ['record' => $report]));
    }

    public function infolist(Schema $schema): Schema
    {
        if (! Utils::shouldShowReportInfoSection()) {
            return $schema->schema([]);
        }

        return $schema->schema([
            Section::make(__('data-lens::data-lens.resource.label') . ' ' . __('data-lens::data-lens.fields.info'))
                ->description(__('data-lens::data-lens.resource.info_section_description'))
                ->columns(2)
                ->collapsible()
                ->collapsed()
                ->persistCollapsed()
                ->id('report-info-section')
                ->icon('heroicon-o-information-circle')
                ->schema([
                    TextEntry::make('name')
                        ->label(__('data-lens::data-lens.fields.name')),
                    TextEntry::make('data_model')
                        ->label(__('data-lens::data-lens.fields.data_model'))
                        ->formatStateUsing(fn ($state): string => is_string($state) && $state !== ''
                            ? ModelLabelResolver::singular($state)
                            : ''),
                    TextEntry::make('users.name')
                        ->label(__('data-lens::data-lens.fields.shared_with'))
                        ->listWithLineBreaks()
                        ->bulleted()
                        ->placeholder(__('data-lens::data-lens.report.no_shared_users'))
                        ->visible(Utils::isUserSharingEnabled(...)),

                    TextEntry::make('api_status')
                        ->label(__('data-lens::data-lens.fields.api_access'))
                        ->visible(Utils::isApiEnabled(...))
                        ->formatStateUsing(function ($record): string {
                            $apiSettings = $record->getApiSettings();

                            if (! $apiSettings->enabled) {
                                return __('data-lens::data-lens.api.disabled');
                            }

                            $authType = match ($apiSettings->authType) {
                                ApiAuthType::NONE => __('data-lens::data-lens.api.public_api'),
                                ApiAuthType::API_KEY => __('data-lens::data-lens.api.api_key'),
                                ApiAuthType::SANCTUM => __('data-lens::data-lens.api.sanctum'),
                                default => __('data-lens::data-lens.api.unknown')
                            };

                            return __('data-lens::data-lens.api.enabled') . " ({$authType})";
                        })
                        ->badge()
                        ->default('settings.api.enabled')
                        ->color(fn ($record): string => $record->getApiSettings()->enabled ? 'success' : 'gray'),

                    TextEntry::make('filters')
                        ->label(__('data-lens::data-lens.fields.filters'))
                        ->formatStateUsing(function ($state, $record): string {
                            if (empty($state)) {
                                return e(__('data-lens::data-lens.filters.no_filters'));
                            }

                            $filterTexts = [];
                            foreach ($state as $filterGroup) {
                                // Convert to array if it's a Data object
                                $filterGroupArray = is_object($filterGroup) ? $filterGroup->toArray() : $filterGroup;
                                $text = FilterTextRepresentation::forFilterGroup($filterGroupArray, $record->data_model);
                                if ($text && $text !== __('data-lens::data-lens.filters.no_conditions')) {
                                    $filterTexts[] = e($text);
                                }
                            }

                            if ($filterTexts === []) {
                                return e(__('data-lens::data-lens.filters.no_filters'));
                            }

                            // If only one filter group, return it without parentheses
                            if (count($filterTexts) === 1) {
                                return $filterTexts[0];
                            }

                            // If multiple filter groups, add parentheses and use the global logic operator
                            $globalOperator = $record->settings?->filters?->globalLogicOperator?->value ?? 'or';

                            // Color the operator
                            $coloredOperator = $globalOperator === 'and'
                                ? '<span style="font-weight: 600; color: #3b82f6;">AND</span>'
                                : '<span style="font-weight: 600; color: #f97316;">OR</span>';

                            // Wrap each filter group in parentheses for clarity
                            $wrappedFilters = array_map(fn (string $text): string => '(' . $text . ')', $filterTexts);

                            // Join with colored operator and line breaks for readability
                            return implode('<br />' . $coloredOperator . '<br />', $wrappedFilters);
                        })
                        ->columnSpanFull()
                        ->html(),
                ])->columnSpanFull(),
        ]);
    }

    private function normalizeFilterGroupData(array $filters): array
    {
        return array_map(function (array $filterGroup): array {
            if (! Arr::has($filterGroup, 'type')) {
                $filterGroup['type'] = 'filter_group';
            }

            if (! Arr::has($filterGroup, 'logic_operator')) {
                $filterGroup['logic_operator'] = 'and';
            }

            if (! Arr::has($filterGroup, 'data.expressions')) {
                Arr::set($filterGroup, 'data.expressions', []);
            }

            return $filterGroup;
        }, $filters);
    }

    public function getRelationManagers(): array
    {
        $relations = [];

        if (Utils::integrationAdvancedTablesEnabled()) {
            $relations[] = ResultsRelationManagerWithFilters::class;
        } else {
            $relations[] = ResultsRelationManager::class;
        }

        // Clear the registry and register summaries in order
        SummaryRelationManager::clearRegistry();

        foreach ($this->getRecord()->summaries as $summary) {
            // Register the summary in the global registry for tab title access
            SummaryRelationManager::registerSummary($this->getRecord(), $summary);

            $relations[] = SummaryRelationManager::make([
                'summaryRecord' => $summary,
                'summaryId' => $summary->id,
            ]);
        }

        return $relations;
    }

    protected function getAvailableColumnsForReport(CustomReport $report): array
    {
        return (new ReportDataService)->summaryFieldOptions($report);
    }

    protected function getSummaryTableForm(): array
    {
        $report = $this->getRecord();
        $availableColumns = $this->getAvailableColumnsForReport($report);

        return SummaryForm::configure(
            new Schema,
            isEditing: false,
            customReport: $report,
            availableColumns: $availableColumns
        )->getComponents();
    }

    protected function createSummaryTable(array $data): void
    {
        $report = $this->getRecord();
        $configuration = $this->buildSummaryConfiguration($data);

        $report->summaries()->create([
            'name' => $data['name'],
            'configuration' => $configuration,
            'cache_enabled' => $data['cache_enabled'] ?? true, // Use unified field name
        ]);

        $this->notifySummaryCreated($data['name']);
        $this->redirectToSummaryView();
    }

    protected function buildSummaryConfiguration(array $data): array
    {
        return [
            'grouping' => $this->buildGroupingConfiguration($data['group_by_columns']),
            'aggregations' => $this->buildAggregationsConfiguration($data['aggregations']),
        ];
    }

    protected function buildGroupingConfiguration(array $groupByColumns): array
    {
        $columns = [];
        foreach ($groupByColumns as $groupColumn) {
            $columnConfig = ['field_name' => $groupColumn['field_name']];

            if (! empty($groupColumn['group_by'])) {
                $columnConfig['group_by'] = $groupColumn['group_by'];
            }

            $columns[] = $columnConfig;
        }

        return ['columns' => $columns];
    }

    protected function buildAggregationsConfiguration(array $aggregations): array
    {
        return collect($aggregations)->map(fn ($agg): array => [
            'id' => $agg['id'] ?? ($agg['function'] . '_of_' . $agg['source_column']),
            'source_column' => $agg['source_column'],
            'function' => $agg['function'],
            'label' => $agg['label'],
            'type' => $agg['type'] ?? $this->getDefaultAggregationType($agg['function'] ?? null, $agg['source_column'] ?? null),
            'format' => $agg['format'] ?? [],
        ])->toArray();
    }

    protected function getDefaultAggregationType(?string $function, ?string $sourceColumn): string
    {
        return SummaryForm::getDefaultAggregationType($function, $sourceColumn);
    }

    protected function notifySummaryCreated(string $name): void
    {
        Notification::make()
            ->title(__('data-lens::data-lens.summaries.notifications.created_title'))
            ->body(__('data-lens::data-lens.summaries.notifications.created_body', ['name' => $name]))
            ->success()
            ->send();
    }

    protected function redirectToSummaryView(): void
    {
        // Calculate the relation index for the newly created summary
        // There is 1 base relation manager (Results), then summaries follow
        // The newly created summary will be the last one
        $summariesCount = $this->getRecord()->summaries()->count();
        $relationIndex = $summariesCount; // 1 (base) + summariesCount - 1 (0-indexed) = summariesCount

        $this->redirect($this->getResource()::getUrl('view', [
            'record' => $this->getRecord(),
            'relation' => $relationIndex,
        ]));
    }

    public function getHeaderWidgets(): array
    {
        return $this->getWidgetsForPlacement('report_header');
    }

    public function getFooterWidgets(): array
    {
        return $this->getWidgetsForPlacement('report_footer');
    }

    public function getFooterWidgetsColumns(): int | array
    {
        return 12;
    }

    public function getHeaderWidgetsColumns(): int | array
    {
        return 12;
    }

    protected function getWidgetsForPlacement(string $placement): array
    {
        $widgets = [];

        foreach ($this->getRecord()->summaries as $summary) {
            // Get widgets for this specific placement (excluding summary-only placements)
            $summaryWidgets = WidgetService::filterWidgetsByPlacements($summary, [$placement]);
            $widgets = array_merge($widgets, $summaryWidgets);
        }

        return $widgets;
    }
}
