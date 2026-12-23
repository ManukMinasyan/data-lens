<?php

declare(strict_types=1);

namespace Padmission\DataLens\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReportDataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:1000'],
        ];
    }

    public function prepareForValidation(): void
    {
        $this->merge([
            'page' => $this->integer('page', 1),
            'per_page' => $this->integer('per_page', 50),
        ]);
    }
}
