<?php

namespace Padmission\DataLens\Columns\Form;

use Filament\Forms\Components\Field;
use Illuminate\Support\Facades\App;

class OccurrencesPreviewField extends Field
{
    protected string $view = 'data-lens::components.occurrences-preview-field';

    public static function make(?string $name = null): static
    {
        return App::make(static::class, ['name' => $name])->label('');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // This field is only for display and doesn't store a value
        $this->dehydrated(false);

        // Make this read-only
        $this->disabled();

        // Set the label
        $this->label('');
    }
}
