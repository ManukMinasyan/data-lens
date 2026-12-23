<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\Support\Utils;

/**
 * The outline filter builder for a report form.
 *
 * Drop-in replacement for `(new TableRepeaterFilterBuilder)->build()`: it
 * reads and writes the same `filters` and `settings.filters.global_logic_operator`
 * state, so either builder can edit any report.
 */
final class FilterBuilder
{
    /**
     * @param  class-string<Model>|null  $model  The model the filters apply to.
     *                                           Leave it out to read `data_model` from the form.
     * @param  FilterAllowlist|null  $allowlist  Limits the builder to what it lists. Its model is used.
     */
    public static function make(?string $model = null, ?FilterAllowlist $allowlist = null): Group
    {
        $model = $allowlist?->model() ?? $model;

        return Group::make([
            // Selection and picker state. Never saved.
            Hidden::make(FilterOutlineField::UI_STATE_PATH)
                ->dehydrated(false),

            // How top-level groups combine. The classic builder shows this as
            // a select; the outline shows it as the "all / any" switch.
            Hidden::make(FilterOutlineField::GLOBAL_LOGIC_PATH)
                ->default(FilterTree::OR)
                // Records saved without it are queried as "any". Filling it in
                // also keeps the raw form data valid for code that reads it
                // before dehydration, e.g. in a page's beforeSave().
                ->afterStateHydrated(function (Hidden $component, mixed $state): void {
                    if (blank($state)) {
                        $component->state(FilterTree::OR);
                    }
                })
                ->dehydrateStateUsing(fn (mixed $state): string => FilterTree::normalizeLogic($state, FilterTree::OR)),

            FilterOutlineField::make('filters')
                ->modelClass($model)
                ->allowlist($allowlist)
                ->hiddenLabel()
                ->countMatches(fn (): bool => Utils::isFilterBuilderCountEnabled()),
        ])
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => $model !== null || filled($get('data_model')));
    }
}
