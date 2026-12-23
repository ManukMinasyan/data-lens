<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Livewire;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;
use Padmission\DataLens\Filters\Allowlist\FilterLimits;
use Padmission\DataLens\Filters\Builder\FilterBuilder;
use Padmission\DataLens\Tests\Fixtures\Filters\PostFilterAllowlist;

/**
 * A host app exposing the filter builder to end users, limited by an
 * allowlist, e.g. as an advanced table filter.
 */
class AllowlistedFilterForm extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public int $maxGroups = 10;

    public int $maxConditions = 30;

    /**
     * @param  array<int, array<string, mixed>>  $filters
     */
    public function mount(array $filters = [], int $maxGroups = 10, int $maxConditions = 30): void
    {
        $this->maxGroups = $maxGroups;
        $this->maxConditions = $maxConditions;

        $this->form->fill(['filters' => $filters, 'settings' => ['filters' => ['global_logic_operator' => 'and']]]);
    }

    public function form(Schema $schema): Schema
    {
        $allowlist = new PostFilterAllowlist(new FilterLimits(groups: $this->maxGroups, conditions: $this->maxConditions));

        return $schema
            ->components([FilterBuilder::make(allowlist: $allowlist)])
            ->statePath('data');
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }
}
