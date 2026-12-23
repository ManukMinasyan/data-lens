<?php

declare(strict_types=1);

namespace Padmission\DataLens\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->api_uuid,
            'name' => $this->name,
            'model' => $this->data_model,
            'columns_count' => $this->columns->count(),
            'filters_count' => $this->filters->count(),
            'created_at' => $this->created_at,
        ];
    }
}
