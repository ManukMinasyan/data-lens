<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Livewire;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;
use Padmission\DataLens\Filters\Builder\FilterBuilder;
use Padmission\DataLens\Tests\Fixtures\Models\Post;

/**
 * A host app's own form using the filter builder, with no `data_model`
 * field, like an "eligibility rules" form that always filters one model.
 */
class HostFilterForm extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([FilterBuilder::make(Post::class)])
            ->statePath('data');
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }
}
