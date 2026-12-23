<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Inputs;

use Exception;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\FilterValidationRules;
use Padmission\DataLens\Services\CustomFieldOptionsService;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Support\TenantColumnInspector;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;

class TextInputBuilder extends AbstractFilterInputBuilder
{
    /**
     * Maximum number of suggestions to show in datalists
     */
    protected const int MAX_SUGGESTIONS = 20;

    /**
     * Operators that should show datalist suggestions
     */
    protected array $selectPreferredOperators = [
        TextCondition::EQUALS->value,
        TextCondition::NOT_EQUALS->value,
    ];

    public function build(?string $model = null): Component
    {
        return TextInput::make('text_value')
            ->visible(fn (Get $get): bool => $this->shouldHandle($get, $model) && $this->shouldShowValueInput($get, $model))
            ->label(__('data-lens::data-lens.filters.value'))
            ->columnSpan(1)
            ->live(debounce: 300)
            ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                if ($this->shouldHandle($get, $model)) {
                    $component->state($get('value'));
                }
            })
            ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                if ($this->shouldHandle($get, $model)) {
                    $set('value', $state);
                }
            })
            ->dehydrated(false)
            ->datalist(function (Get $get) use ($model) {
                $field = $get('field');
                $operator = $get('operator');

                if (empty($field) || empty($operator) || ! in_array($operator, $this->selectPreferredOperators)) {
                    return [];
                }

                if (! $this->mayRevealValues($model, $field)) {
                    return [];
                }

                $value = Str::of($get('text_value'))->trim()->lower()->toString();

                // Handle custom fields via CustomFieldOptionsService
                if (ModelService::isCustomField($field)) {
                    return CustomFieldOptionsService::getTextSuggestions(
                        $model,
                        $field,
                        $value,
                        self::MAX_SUGGESTIONS
                    );
                }

                // Standard fields: query the model's table directly
                $fieldString = Str::of($field)->trim()->toString();

                try {
                    $native = app($model);
                    $instance = clone $native;
                    $instance->setConnection(DataLens::resolveConnectionFor($instance));

                    $query = $instance->newQuery()->select($fieldString);

                    if (Utils::isTenantEnabled() && TenantColumnInspector::shouldApplyTenantScope($native, $instance)) {
                        $tenantId = TenantResolver::getTenantId();

                        if ($tenantId === null) {
                            return [];
                        }

                        $query->where($instance->qualifyColumn(Utils::getTenantKeyName()), $tenantId);
                    }

                    if (! empty($value)) {
                        $this->applyCaseInsensitiveLike($query, $fieldString, $value);
                    }

                    return $query
                        ->whereNotNull($fieldString)
                        ->where($fieldString, '!=', '')
                        ->distinct()
                        ->orderBy($fieldString)
                        ->limit(self::MAX_SUGGESTIONS)
                        ->pluck($fieldString)
                        ->unique()
                        ->values()
                        ->toArray();
                } catch (Exception $e) {
                    Log::warning('Error fetching values for field: ' . $e->getMessage(), [
                        'model' => $model,
                        'field' => $fieldString,
                        'exception' => $e,
                    ]);

                    return [];
                }
            })
            ->placeholder(__('data-lens::data-lens.filters.enter_value'))
            ->required(function (Get $get) use ($model): bool {
                if (! $this->shouldShowValueInput($get, $model)) {
                    return false;
                }

                return $this->shouldHandle($get, $model);
            })
            ->rules(function (Get $get) use ($model): array {
                if (! $this->shouldShowValueInput($get, $model)) {
                    return [];
                }

                return $this->shouldHandle($get, $model) ? FilterValidationRules::textValueRules() : [];
            });
    }

    private function mayRevealValues(?string $model, string $field): bool
    {
        // Callers vet the model (the classic builder drops one the report builder doesn't
        // offer); only reveal values of a column the column rules allow.
        if ($model === null || ModelService::isDataLensModel($model)) {
            return false;
        }

        $field = trim($field);

        return array_key_exists(ModelService::normalizeCustomFieldName($field), ModelService::getModelFields($model))
            && (ModelService::isCustomField($field) || ModelService::isFieldAllowed($model, $field));
    }

    public function getFilterType(): FilterType
    {
        return FilterType::TEXT;
    }

    /**
     * Apply case-insensitive LIKE query optimized for the database driver
     */
    private function applyCaseInsensitiveLike($query, string $field, string $value): void
    {
        $driver = $query->getConnection()->getDriverName();
        $escapedField = SafeIdentifierEscaper::escapeColumnName($field);
        $escapedValue = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);

        if ($driver === 'pgsql') {
            // PostgreSQL: Use ILIKE for better performance (natively case-insensitive)
            // Note: $value is already lowercased, but ILIKE is case-insensitive anyway
            $query->where($field, 'ILIKE', '%' . $escapedValue . '%');
        } else {
            // MySQL and others: Use LOWER() with LIKE
            // Note: $value is already lowercased from line 48
            $query->whereRaw('LOWER(' . $escapedField . ') LIKE ?', ['%' . $escapedValue . '%']);
        }
    }
}
