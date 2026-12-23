<?php

namespace Padmission\DataLens\Resources\CustomReportResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Resources\CustomReportResource\Components\ApiAccessComponent;
use Padmission\DataLens\Support\RelationshipPathSegment;

class EditCustomReport extends EditRecord
{
    protected static string $resource = CustomReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (isset($data['settings']['api']) && is_array($data['settings']['api'])) {
            unset($data['settings']['api']['api_key']);
        }

        // Always use raw column data for forms to avoid cast issues
        $rawColumns = $this->record->getRawOriginal('columns');
        $data['columns'] = $rawColumns
            ? (json_decode((string) $rawColumns, true) ?: [])
            : [];

        $data['columns'] = array_map(
            RelationshipPathSegment::decodeColumnRelationship(...),
            $data['columns'],
        );

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ApiAccessComponent::preserveExistingApiKey($data, $this->record);
    }
}
