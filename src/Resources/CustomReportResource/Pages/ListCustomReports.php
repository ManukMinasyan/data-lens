<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;

class ListCustomReports extends ListRecords
{
    public const string MINE_TAB = 'mine';

    public const string SHARED_WITH_ME_TAB = 'shared_with_me';

    public const string SHARED_WITH_TEAM_TAB = 'shared_with_team';

    public const string ALL_REPORTS_TAB = 'all_reports';

    protected static string $resource = CustomReportResource::class;

    /**
     * @return array<string>
     */
    public function getRenderHookScopes(): array
    {
        return [...parent::getRenderHookScopes(), self::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * Each tab narrows the resource's visibility query, so the tabs only group
     * the reports the user can already see. Without any sharing there is
     * nothing to group, so the listing stays a single table.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tabs = [
            self::MINE_TAB => Tab::make(__('data-lens::data-lens.list_tabs.mine', ['label' => Utils::getResourcePluralLabel()]))
                ->icon('heroicon-o-user')
                ->modifyQueryUsing(fn (Builder $query): Builder => static::scopeToCreatedByCurrentUser($query)),
        ];

        if (Utils::isUserSharingEnabled()) {
            $tabs[self::SHARED_WITH_ME_TAB] = Tab::make(__('data-lens::data-lens.list_tabs.shared_with_me'))
                ->icon('heroicon-o-share')
                ->modifyQueryUsing(fn (Builder $query): Builder => static::scopeToSharedWithCurrentUser($query)->with(['creator', 'users']));
        }

        // The visibility query only adds tenant-shared reports when a tenant is resolved.
        if (Utils::isTenantSharingEnabled() && TenantResolver::getTenantId() !== null) {
            $tabs[self::SHARED_WITH_TEAM_TAB] = Tab::make(__('data-lens::data-lens.list_tabs.shared_with_team'))
                ->icon('heroicon-o-user-group')
                ->modifyQueryUsing(fn (Builder $query): Builder => static::scopeToSharedWithCurrentTeam($query)->with('creator'));
        }

        if (static::canListAllReports()) {
            $tabs[self::ALL_REPORTS_TAB] = Tab::make(__('data-lens::data-lens.list_tabs.all_reports'))
                ->icon('heroicon-o-rectangle-stack')
                ->modifyQueryUsing(fn (Builder $query): Builder => static::scopeToCurrentTenant($query)->with('creator'));
        }

        return count($tabs) > 1 ? $tabs : [];
    }

    /**
     * The All Reports tab drops the resource's visibility query, so it is only
     * offered when the host approves the user and, on a tenant-aware install,
     * a tenant is resolved to keep the listing inside it.
     */
    protected static function canListAllReports(): bool
    {
        if (! DataLens::shouldShowAllReportsTab()) {
            return false;
        }

        return ! Utils::isTenantEnabled() || TenantResolver::getTenantId() !== null;
    }

    /**
     * Checked by the resource's visibility query, so the approval is checked
     * again on every request instead of trusting the tab key the browser sent.
     */
    public function isAllReportsTabActive(): bool
    {
        return $this->activeTab === self::ALL_REPORTS_TAB && static::canListAllReports();
    }

    /**
     * Filament lists every visible report when the tab key is unknown (for
     * example `?tab=` in the URL), which would put the reports back together
     * and skip the tabs' membership rules, so an unknown key falls back to the
     * default tab.
     */
    protected function loadDefaultActiveTab(): void
    {
        $this->forgetUnknownActiveTab();

        parent::loadDefaultActiveTab();
    }

    public function updatedActiveTab(): void
    {
        if ($this->forgetUnknownActiveTab()) {
            $this->activeTab = (string) $this->getDefaultActiveTab();
        }

        parent::updatedActiveTab();
    }

    protected function forgetUnknownActiveTab(): bool
    {
        $tabs = $this->getCachedTabs();

        if ($tabs === [] || array_key_exists((string) $this->activeTab, $tabs)) {
            return false;
        }

        $this->activeTab = null;

        return true;
    }

    /**
     * Opens on the first tab that lists something, so a user who has created
     * no reports but was sent some lands on them instead of an empty tab.
     * Runs before the table is booted, so it builds the table's query itself
     * (visibility and any `configureTableUsing()` changes, no tab yet). Drafts
     * do not count: the list opens filtered to saved reports.
     */
    public function getDefaultActiveTab(): string | int | null
    {
        $tabs = $this->getCachedTabs();

        foreach ($tabs as $key => $tab) {
            // All Reports is something an administrator opens on purpose.
            if ($key === self::ALL_REPORTS_TAB) {
                continue;
            }

            $query = $this->makeTable()->getQuery();

            if ($query instanceof Builder && $tab->modifyQuery($query)->where($query->qualifyColumn('is_draft'), false)->exists()) {
                return $key;
            }
        }

        return array_key_first($tabs);
    }

    public function table(Table $table): Table
    {
        // A report created from a shared tab would belong to the user, not to
        // the tab they were looking at. Any condition the host already set on
        // the action still applies.
        if (($createAction = $table->getAction('create')) instanceof Action) {
            $configuredCreateAction = clone $createAction;

            $createAction->hidden(fn (): bool => $this->isSharedTabActive() || $configuredCreateAction->isHidden());
        }

        // Keeps the empty state the resource (or a `configureTableUsing()`
        // callback) set up for My Custom Reports.
        $configuredTable = clone $table;

        return $table
            ->emptyStateHeading(fn (): string | Htmlable => match ($this->activeTab) {
                self::SHARED_WITH_ME_TAB => __('data-lens::data-lens.list_tabs.shared_with_me_empty_heading'),
                self::SHARED_WITH_TEAM_TAB => __('data-lens::data-lens.list_tabs.shared_with_team_empty_heading'),
                default => $configuredTable->getEmptyStateHeading(),
            })
            ->emptyStateDescription(fn (): string | Htmlable | null => match ($this->activeTab) {
                self::SHARED_WITH_ME_TAB => __('data-lens::data-lens.list_tabs.shared_with_me_empty_description'),
                self::SHARED_WITH_TEAM_TAB => __('data-lens::data-lens.list_tabs.shared_with_team_empty_description'),
                default => $configuredTable->getEmptyStateDescription(),
            })
            ->pushColumns([
                TextColumn::make('shared_by')
                    ->label(__('data-lens::data-lens.list_tabs.shared_by'))
                    ->state(fn (CustomReport $record): ?string => $record->creator instanceof Model
                        ? Filament::getUserName($record->creator)
                        : null)
                    ->placeholder(__('data-lens::data-lens.list_tabs.unknown_user'))
                    ->visible(fn (): bool => $this->isSharedTabActive()),
                TextColumn::make('created_by')
                    ->label(__('data-lens::data-lens.list_tabs.created_by'))
                    ->state(fn (CustomReport $record): ?string => $record->creator instanceof Model
                        ? Filament::getUserName($record->creator)
                        : null)
                    ->placeholder(__('data-lens::data-lens.list_tabs.unknown_user'))
                    ->visible(fn (): bool => $this->activeTab === self::ALL_REPORTS_TAB),
            ]);
    }

    protected static function scopeToCreatedByCurrentUser(Builder $query): Builder
    {
        return $query->where(static::creatorKeyName($query), auth()->id());
    }

    /**
     * Membership is checked through the report model's `users()` relationship,
     * so a host model that constrains that relationship (for example by
     * tenant) constrains this tab the same way.
     */
    protected static function scopeToSharedWithCurrentUser(Builder $query): Builder
    {
        return static::scopeToNotCreatedByCurrentUser($query)
            ->whereHas('users', fn (Builder $users): Builder => $users->whereKey(auth()->id()));
    }

    /**
     * Reports shared with the user directly are already listed under Shared
     * with Me, so this tab only adds the ones reaching them through their team.
     */
    protected static function scopeToSharedWithCurrentTeam(Builder $query): Builder
    {
        return static::scopeToNotCreatedByCurrentUser($query)
            ->where($query->qualifyColumn('shared_with_tenant'), true)
            ->when(
                Utils::isUserSharingEnabled(),
                fn (Builder $query): Builder => $query->whereDoesntHave('users', fn (Builder $users): Builder => $users->whereKey(auth()->id())),
            );
    }

    /**
     * Hosts usually scope reports to the tenant already (Filament tenancy or a
     * global scope); this keeps All Reports inside it when they don't.
     */
    protected static function scopeToCurrentTenant(Builder $query): Builder
    {
        if (! Utils::isTenantEnabled()) {
            return $query;
        }

        return $query->where($query->qualifyColumn(Utils::getTenantKeyName()), TenantResolver::getTenantId());
    }

    protected static function scopeToNotCreatedByCurrentUser(Builder $query): Builder
    {
        $creatorKey = static::creatorKeyName($query);

        return $query->where(fn (Builder $query): Builder => $query
            ->whereNull($creatorKey)
            ->orWhere($creatorKey, '!=', auth()->id()));
    }

    protected static function creatorKeyName(Builder $query): string
    {
        /** @var CustomReport $report */
        $report = $query->getModel();

        return $report->creator()->getQualifiedForeignKeyName();
    }

    protected function isSharedTabActive(): bool
    {
        return in_array($this->activeTab, [self::SHARED_WITH_ME_TAB, self::SHARED_WITH_TEAM_TAB], true);
    }
}
