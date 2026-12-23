<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\CustomFields;

use Relaticle\CustomFields\FieldTypeSystem\BaseFieldType;
use Relaticle\CustomFields\FieldTypeSystem\FieldSchema;
use Relaticle\CustomFields\Filament\Integration\Components\Forms\TagsInputComponent;
use Relaticle\CustomFields\Filament\Integration\Components\Infolists\MultiChoiceEntry;
use Relaticle\CustomFields\Filament\Integration\Components\Tables\Columns\MultiChoiceColumn;

final class RowsFieldType extends BaseFieldType
{
    public function configure(): FieldSchema
    {
        return FieldSchema::multiChoice()
            ->key('rows')
            ->label('Rows')
            ->icon('heroicon-o-squares-plus')
            ->formComponent(TagsInputComponent::class)
            ->tableColumn(MultiChoiceColumn::class)
            ->infolistEntry(MultiChoiceEntry::class)
            ->searchable(false)
            ->sortable(false)
            ->filterable(false)
            ->withoutUserOptions()
            ->withArbitraryValues();
    }
}
