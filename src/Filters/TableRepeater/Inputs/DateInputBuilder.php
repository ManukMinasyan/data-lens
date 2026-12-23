<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Inputs;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\DatabaseColumnType;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\FilterValidationRules;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Filters\CustomFieldFilterTypes;
use Throwable;

class DateInputBuilder extends AbstractFilterInputBuilder
{
    /**
     * @var array<string, bool>
     */
    private static array $schemaDateTimeColumns = [];

    public function build(?string $model = null): Component
    {
        return Grid::make()
            ->columnSpan(1)
            ->visible(fn (Get $get): bool => $this->shouldHandle($get, $model)
                && $this->shouldShowValueInput($get, $model)
                && in_array($get('value_source'), [null, '', 'literal'], true))
            ->schema([
                $this->buildRelativeDateInput($model),
                $this->buildSingleDateInput($model),
                $this->buildDateRangeInput($model),
            ]);
    }

    protected function buildRelativeDateInput(?string $model): Grid
    {
        return Grid::make()
            ->columns(2)
            ->visible(fn (Get $get): bool => $this->isRelativeDateOperator($this->getOperator($get)))
            ->live()
            ->schema([
                TextInput::make('relative_date_value')
                    ->label(__('data-lens::data-lens.filters.value'))
                    ->numeric()
                    ->minValue(1)
                    ->placeholder(__('data-lens::data-lens.filters.enter_value'))
                    ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                        if ($this->shouldHandleRelativeDate($get, $model)) {
                            $component->state($get('value'));
                        }
                    })
                    ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                        if ($this->shouldHandleRelativeDate($get, $model)) {
                            $set('value', $state);
                        }
                    })
                    ->dehydrated(false)
                    ->required(fn (Get $get): bool => $this->shouldRequireRelativeDateValue($get, $model))
                    ->rules(fn (Get $get): array => $this->getRelativeDateValueRules($get, $model)),

                Select::make('date_unit')
                    ->label(__('data-lens::data-lens.filters.time_unit'))
                    ->options(fn (): array => collect(DateTimeUnit::cases())
                        ->mapWithKeys(fn (DateTimeUnit $unit): array => [$unit->value => $unit->label()])
                        ->toArray())
                    ->default(DateTimeUnit::DAYS->value)
                    ->required(fn (Get $get): bool => $this->shouldRequireRelativeDateValue($get, $model))
                    ->rules(fn (Get $get): array => $this->getDateUnitRules($get, $model)),
            ]);
    }

    protected function buildSingleDateInput(?string $model): DateTimePicker
    {
        return DateTimePicker::make('date_value')
            ->label(__('data-lens::data-lens.filters.value'))
            ->time(fn (Get $get): bool => $this->isDateTimeField($get, $model))
            ->visible(fn (Get $get): bool => $this->isSingleDateOperator($get))
            ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                if ($this->shouldHandleSingleDate($get, $model)) {
                    $component->state($get('value'));
                }
            })
            ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                if ($this->shouldHandleSingleDate($get, $model)) {
                    $set('value', $state);
                }
            })
            ->dehydrated(false)
            ->required(fn (Get $get): bool => $this->shouldRequireSingleDateValue($get, $model))
            ->rules(fn (Get $get): array => $this->getSingleDateValueRules($get, $model));
    }

    protected function buildDateRangeInput(?string $model): Grid
    {
        return Grid::make(2)
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => $this->isDateRangeOperator($this->getOperator($get)))
            ->live()
            ->schema([
                DateTimePicker::make('date_value_start')
                    ->label(__('data-lens::data-lens.filters.start_date'))
                    ->time(fn (Get $get): bool => $this->isDateTimeField($get, $model))
                    ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                        if ($this->shouldHandleDateRange($get, $model)) {
                            $component->state($get('value_start'));
                        }
                    })
                    ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                        if ($this->shouldHandleDateRange($get, $model)) {
                            $set('value_start', $state);
                        }
                    })
                    ->dehydrated(false)
                    ->required(fn (Get $get): bool => $this->shouldRequireDateRangeValue($get, $model))
                    ->rules(fn (Get $get): array => $this->getDateRangeStartRules($get, $model)),

                DateTimePicker::make('date_value_end')
                    ->label(__('data-lens::data-lens.filters.end_date'))
                    ->time(fn (Get $get): bool => $this->isDateTimeField($get, $model))
                    ->after('date_value_start')
                    ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                        if ($this->shouldHandleDateRange($get, $model)) {
                            $component->state($get('value_end'));
                        }
                    })
                    ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                        if ($this->shouldHandleDateRange($get, $model)) {
                            $set('value_end', $state);
                        }
                    })
                    ->dehydrated(false)
                    ->required(fn (Get $get): bool => $this->shouldRequireDateRangeValue($get, $model))
                    ->rules(fn (Get $get): array => $this->getDateRangeEndRules($get, $model)),
            ]);
    }

    public function getFilterType(): FilterType
    {
        return FilterType::DATE;
    }

    protected function isSingleDateOperator(Get $get): bool
    {
        $operator = $this->getOperator($get);

        return ! $this->isDateRangeOperator($operator) && ! $this->isRelativeDateOperator($operator);
    }

    protected function isDateRangeOperator(?string $operator): bool
    {
        if (in_array($operator, [null, '', '0'], true)) {
            return false;
        }

        return in_array($operator, [
            DateCondition::BETWEEN->value,
            DateCondition::NOT_BETWEEN->value,
        ]);
    }

    protected function isRelativeDateOperator(?string $operator): bool
    {
        if (in_array($operator, [null, '', '0'], true)) {
            return false;
        }

        return in_array($operator, [
            DateCondition::IN_THE_LAST->value,
            DateCondition::IN_THE_NEXT->value,
            DateCondition::LAST_X_DAYS->value,
            DateCondition::LAST_X_WEEKS->value,
            DateCondition::LAST_X_MONTHS->value,
            DateCondition::NEXT_X_DAYS->value,
            DateCondition::NEXT_X_WEEKS->value,
            DateCondition::NEXT_X_MONTHS->value,
        ]);
    }

    protected function shouldHandleRelativeDate(Get $get, ?string $model): bool
    {
        return $this->shouldHandle($get, $model) && $this->isRelativeDateOperator($this->getOperator($get));
    }

    protected function shouldHandleSingleDate(Get $get, ?string $model): bool
    {
        return $this->shouldHandle($get, $model) && $this->isSingleDateOperator($get);
    }

    protected function shouldHandleDateRange(Get $get, ?string $model): bool
    {
        return $this->shouldHandle($get, $model) && $this->isDateRangeOperator($this->getOperator($get));
    }

    protected function shouldRequireRelativeDateValue(Get $get, ?string $model): bool
    {
        if (! $this->shouldShowValueInput($get, $model) || ! $this->isRelativeDateOperator($this->getOperator($get))) {
            return false;
        }

        return $this->shouldHandle($get, $model);
    }

    protected function shouldRequireSingleDateValue(Get $get, ?string $model): bool
    {
        if (! $this->shouldShowValueInput($get, $model) || ! $this->isSingleDateOperator($get)) {
            return false;
        }

        return $this->shouldHandle($get, $model);
    }

    protected function shouldRequireDateRangeValue(Get $get, ?string $model): bool
    {
        if (! $this->shouldShowValueInput($get, $model) || ! $this->isDateRangeOperator($this->getOperator($get))) {
            return false;
        }

        return $this->shouldHandle($get, $model);
    }

    protected function getRelativeDateValueRules(Get $get, ?string $model): array
    {
        if (! $this->shouldRequireRelativeDateValue($get, $model)) {
            return [];
        }

        return ['required', 'integer', 'min:1'];
    }

    protected function getDateUnitRules(Get $get, ?string $model): array
    {
        if (! $this->shouldRequireRelativeDateValue($get, $model)) {
            return [];
        }

        return ['required', 'string', 'in:days,weeks,months,quarters,years'];
    }

    protected function getSingleDateValueRules(Get $get, ?string $model): array
    {
        if (! $this->shouldRequireSingleDateValue($get, $model)) {
            return [];
        }

        return FilterValidationRules::dateValueRules();
    }

    protected function getDateRangeStartRules(Get $get, ?string $model): array
    {
        if (! $this->shouldRequireDateRangeValue($get, $model)) {
            return [];
        }

        return FilterValidationRules::dateRangeStartRules();
    }

    protected function getDateRangeEndRules(Get $get, ?string $model): array
    {
        if (! $this->shouldRequireDateRangeValue($get, $model)) {
            return [];
        }

        return FilterValidationRules::dateRangeEndRules();
    }

    protected function isDateTimeField(Get $get, ?string $model): bool
    {
        if ($model === null) {
            return false;
        }

        $field = $get('field');
        if (blank($field)) {
            return false;
        }

        if (ModelService::isCustomField($field)) {
            return $this->isCustomFieldDateTime($model, $field);
        }

        [$fieldName, $targetModel] = $this->resolveFieldAndModel($field, $model);

        return $this->isDateTimeFromModelOrSchema($targetModel, $fieldName);
    }

    protected function isCustomFieldDateTime(string $model, string $field): bool
    {
        try {
            $modelInstance = new $model;
            $customField = ModelService::getCustomField($modelInstance, $field);

            return CustomFieldFilterTypes::isDateTime(CustomFieldFilterTypes::typeOf($customField));
        } catch (Throwable) {
            return false;
        }
    }

    protected function resolveFieldAndModel(string $field, string $model): array
    {
        $fieldName = $field;
        $targetModel = $model;

        if (str_contains($field, '.')) {
            $parts = explode('.', $field);
            $fieldName = array_pop($parts);

            try {
                foreach ($parts as $relationship) {
                    $relatedModel = ModelService::getClassFromRelationship($targetModel, $relationship);
                    if ($relatedModel !== null) {
                        $targetModel = $relatedModel;
                    }
                }
            } catch (Throwable) {
                // Use original model if resolution fails
            }
        }

        return [$fieldName, $targetModel];
    }

    protected function isDateTimeFromModelOrSchema(string $targetModel, string $fieldName): bool
    {
        try {
            if (! class_exists($targetModel)) {
                return false;
            }

            /** @var Model $modelInstance */
            $modelInstance = new $targetModel;

            if ($this->isDateTimeFromCast($modelInstance, $fieldName)) {
                return true;
            }

            if ($this->isDateOnlyFromCast($modelInstance, $fieldName)) {
                return false;
            }

            return $this->isDateTimeFromSchema($modelInstance, $fieldName);
        } catch (Throwable) {
            return false;
        }
    }

    protected function isDateTimeFromCast(Model $model, string $field): bool
    {
        $casts = $model->getCasts();
        if (! isset($casts[$field])) {
            return false;
        }

        $castType = (string) $casts[$field];

        return str_contains($castType, 'datetime') || str_contains($castType, 'timestamp');
    }

    protected function isDateOnlyFromCast(Model $model, string $field): bool
    {
        $casts = $model->getCasts();
        if (! isset($casts[$field])) {
            return false;
        }

        return str_contains((string) $casts[$field], 'date');
    }

    /**
     * Remembered per process: the editor asks on every round-trip while a date
     * condition is open, and each answer costs three schema queries. Column
     * types only change with a deploy.
     */
    protected function isDateTimeFromSchema(Model $model, string $field): bool
    {
        $table = $model->getTable();
        $connection = DataLens::resolveConnectionFor($model);
        $key = DataLens::resolvedConnectionName($model) . '.' . $table . '.' . $field;

        if (array_key_exists($key, self::$schemaDateTimeColumns)) {
            return self::$schemaDateTimeColumns[$key];
        }

        $schema = Schema::connection($connection);

        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $field)) {
            return self::$schemaDateTimeColumns[$key] = false;
        }

        $columnType = $schema->getColumnType($table, $field);
        $dbColumnType = DatabaseColumnType::fromType($columnType);

        return self::$schemaDateTimeColumns[$key] = in_array($dbColumnType, [DatabaseColumnType::DATETIME, DatabaseColumnType::TIMESTAMP], true);
    }
}
