<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Throwable;

class CalculatedFieldConfigAction
{
    private array $originalLabels = [];

    public static function make(): self
    {
        return Container::getInstance()->make(self::class);
    }

    public function build(): Action
    {
        return $this->buildWithContext();
    }

    public function buildWithFormContext(): Action
    {
        return Action::make('configureCalculatedField')
            ->modalHeading(__('data-lens::data-lens.columns.configure_calculated_field'))
            ->modalDescription(__('data-lens::data-lens.columns.calculated_field.description'))
            ->modalWidth('4xl')
            ->icon('heroicon-o-calculator')
            ->tooltip(__('data-lens::data-lens.columns.configure_calculated_field'))
            ->color('gray')
            ->visible(function (Get $get): bool {
                $classification = $this->getEffectiveClassification($get);

                return $classification === ColumnClassification::CALCULATED->value;
            })
            ->form(fn (Get $get): array =>
                // Pass the columns data to the form schema
                $this->getFormSchemaWithColumns($get))
            ->fillForm(fn (Get $get): array => $this->getMountData($get))
            ->action(fn (array $data, Set $set, Get $get) => $this->handleFormSubmission($data, $set, $get));
    }

    private function buildWithContext(): Action
    {
        return $this->buildWithFormContext();
    }

    private function getFormSchemaWithColumns(Get $get): array
    {
        // Get all columns from the parent repeater
        $allColumns = $this->getAllColumnsFromParent($get);
        $currentField = $get('field');

        return $this->buildFormSchemaWithData($allColumns, $currentField);
    }

    private function getAllColumnsFromParent(Get $get): array
    {
        // When the action is triggered, we're in the repeater item context
        // We need to get all columns from the parent repeater
        $repeaterPath = '../..';
        $allColumns = [];

        // Get the entire repeater state
        $repeaterState = $get($repeaterPath);
        if (is_array($repeaterState)) {
            foreach ($repeaterState as $column) {
                if (is_array($column) && isset($column['field'])) {
                    $allColumns[] = $column;
                }
            }
        }

        return $allColumns;
    }

    private function buildFormSchemaWithData(array $allColumns, ?string $currentField): array
    {
        return $this->getFormSchema($allColumns, $currentField);
    }

    private function isDateOperation(?string $operation): bool
    {
        if ($operation === null) {
            return false;
        }

        $op = CalculatedFieldOperation::tryFrom($operation);

        return $op instanceof CalculatedFieldOperation && $op->isDateOperation();
    }

    private function isDateDiff(?string $operation): bool
    {
        return $operation === CalculatedFieldOperation::DATE_DIFF->value;
    }

    private function getFormSchema(array $allColumns = [], ?string $currentField = null): array
    {
        return [
            Section::make(__('data-lens::data-lens.columns.calculated_field.expression'))
                ->description(__('data-lens::data-lens.columns.calculated_field.expression_help'))
                ->schema([
                    Grid::make(5)
                        ->schema([
                            // LEFT OPERAND GROUP
                            Group::make([
                                ToggleButtons::make('left_type')
                                    ->label(__('data-lens::data-lens.columns.calculated_field.left_operand'))
                                    ->options([
                                        'constant' => __('Value'),
                                        'column' => __('Column'),
                                    ])
                                    ->inline()
                                    ->default('constant')
                                    ->live()
                                    ->required()
                                    ->visible(fn (Get $get): bool => ! $this->isDateOperation($get('operation'))),

                                TextInput::make('left_value')
                                    ->hiddenLabel()
                                    ->numeric()
                                    ->placeholder(__('Enter value'))
                                    ->required()
                                    ->visible(fn (Get $get): bool => ! $this->isDateOperation($get('operation')) && $get('left_type') === 'constant')
                                    ->default('0'),

                                Select::make('left_column')
                                    ->hiddenLabel()
                                    ->placeholder(__('Select column'))
                                    ->options(fn (): array => $this->buildColumnOptions($allColumns, $currentField))
                                    ->searchable()
                                    ->required()
                                    ->visible(fn (Get $get): bool => $this->isDateOperation($get('operation')) || $get('left_type') === 'column'),
                            ])->columnSpan(2),

                            // OPERATION
                            Group::make([
                                Select::make('operation')
                                    ->label(__('Operation'))
                                    ->options(
                                        collect(CalculatedFieldOperation::cases())
                                            ->mapWithKeys(fn ($op): array => [$op->value => $op->getSymbol() . ' ' . $op->getLabel()])
                                            ->toArray()
                                    )
                                    ->default(CalculatedFieldOperation::ADD->value)
                                    ->required()
                                    ->live()
                                    ->disablePlaceholderSelection(),

                                Select::make('date_unit')
                                    ->label(__('data-lens::data-lens.columns.calculated_field.date_unit'))
                                    ->options(
                                        collect(DateTimeUnit::cases())
                                            ->mapWithKeys(fn (DateTimeUnit $unit): array => [$unit->value => $unit->label()])
                                            ->toArray()
                                    )
                                    ->default(DateTimeUnit::DAYS->value)
                                    ->required()
                                    ->visible(fn (Get $get): bool => $this->isDateOperation($get('operation'))),
                            ])->columnSpan(1),

                            // RIGHT OPERAND GROUP
                            Group::make([
                                ToggleButtons::make('right_type')
                                    ->label(__('data-lens::data-lens.columns.calculated_field.right_operand'))
                                    ->options([
                                        'constant' => __('Value'),
                                        'column' => __('Column'),
                                    ])
                                    ->inline()
                                    ->default('constant')
                                    ->live()
                                    ->required()
                                    ->visible(fn (Get $get): bool => ! $this->isDateOperation($get('operation'))),

                                TextInput::make('right_value')
                                    ->hiddenLabel()
                                    ->numeric()
                                    ->placeholder(__('Enter value'))
                                    ->required()
                                    ->visible(fn (Get $get): bool => ! $this->isDateOperation($get('operation')) && $get('right_type') === 'constant')
                                    ->default('0'),

                                TextInput::make('right_interval')
                                    ->label(__('data-lens::data-lens.columns.calculated_field.interval_amount'))
                                    ->numeric()
                                    ->placeholder(__('Enter value'))
                                    ->required()
                                    ->visible(fn (Get $get): bool => $this->isDateOperation($get('operation')) && ! $this->isDateDiff($get('operation')))
                                    ->default('1'),

                                Select::make('right_column')
                                    ->hiddenLabel()
                                    ->placeholder(__('Select column'))
                                    ->options(fn (): array => $this->buildColumnOptions($allColumns, $currentField))
                                    ->searchable()
                                    ->required()
                                    ->visible(fn (Get $get): bool => $this->isDateDiff($get('operation')) || (! $this->isDateOperation($get('operation')) && $get('right_type') === 'column')),
                            ])->columnSpan(2),
                        ]),

                    // Preview Section
                    Placeholder::make('preview')
                        ->label(__('Preview'))
                        ->content(fn (Get $get): string => $this->generatePreviewWithColumns($get, $allColumns, $currentField)),
                ]),
        ];
    }

    private function generatePreviewWithColumns(Get $get, array $allColumns, ?string $currentField): string
    {
        $operation = $get('operation') ?? CalculatedFieldOperation::ADD->value;
        $columns = $this->buildColumnOptions($allColumns, $currentField);

        if ($this->isDateOperation($operation)) {
            $leftColumn = $get('left_column');
            $leftDisplay = $columns[$leftColumn] ?? $leftColumn ?? '?';

            $dateUnit = $get('date_unit') ?? DateTimeUnit::DAYS->value;
            $unitLabel = DateTimeUnit::tryFrom($dateUnit)?->label() ?? $dateUnit;

            if ($this->isDateDiff($operation)) {
                $rightColumn = $get('right_column');
                $rightDisplay = $columns[$rightColumn] ?? $rightColumn ?? '?';

                return "{$leftDisplay} ↔ {$rightDisplay} ({$unitLabel})";
            }

            $intervalAmount = $get('right_interval') ?? '?';
            $symbol = $operation === CalculatedFieldOperation::DATE_ADD->value ? '+' : '-';

            return "{$leftDisplay} {$symbol} {$intervalAmount} {$unitLabel}";
        }

        $leftType = $get('left_type') ?? 'constant';
        $rightType = $get('right_type') ?? 'constant';

        if ($leftType === 'constant') {
            $leftDisplay = $get('left_value') ?? '?';
        } else {
            $columnField = $get('left_column');
            $leftDisplay = $columns[$columnField] ?? $columnField ?? '?';
        }

        if ($rightType === 'constant') {
            $rightDisplay = $get('right_value') ?? '?';
        } else {
            $columnField = $get('right_column');
            $rightDisplay = $columns[$columnField] ?? $columnField ?? '?';
        }

        $operationSymbol = CalculatedFieldOperation::tryFrom($operation)?->getSymbol() ?? '?';

        return "{$leftDisplay} {$operationSymbol} {$rightDisplay}";
    }

    private function buildColumnOptions(array $allColumns, ?string $currentField): array
    {
        $options = [];

        foreach ($allColumns as $column) {
            // Skip if missing required data
            if (! isset($column['field'])) {
                continue;
            }
            if (! isset($column['label'])) {
                continue;
            }
            // Skip current field to avoid self-reference
            if ($column['field'] === $currentField) {
                continue;
            }

            $classification = $column['classification'] ??
                ($column['settings']['classification'] ?? 'simple');

            // Check for circular references in calculated columns
            if ($classification === ColumnClassification::CALCULATED->value && $this->wouldCreateCircularReference($column, $currentField)) {
                continue;
            }

            // Build the proper identifier for this column
            $columnKey = $this->buildColumnKey($column, $allColumns);
            $columnLabel = $this->buildColumnLabel($column);

            $options[$columnKey] = $columnLabel;
        }

        // If no columns available, provide minimal defaults
        if ($options === []) {
            return [
                'id' => __('ID'),
                'created_at' => __('Created At'),
                'updated_at' => __('Updated At'),
            ];
        }

        return $options;
    }

    /**
     * Build the proper key/identifier for a column that will be used in SQL generation
     */
    private function buildColumnKey(array $column, array $allColumns = []): string
    {
        $classification = $column['classification'] ??
            ($column['settings']['classification'] ?? 'simple');

        if ($classification === ColumnClassification::CALCULATED->value) {
            return $column['field'] ?? 'calculated_' . uniqid();
        }

        if ($classification === ColumnClassification::AGGREGATE->value &&
            isset($column['aggregate_function'])) {
            if (empty($column['relationship'])) {
                return (string) $column['field'];
            }

            return AggregateColumnNaming::aliasFromArray($column, $allColumns);
        }

        // For simple columns with relationships
        if (! empty($column['relationship'])) {
            return "{$column['relationship']}.{$column['field']}";
        }

        // Default: just use the field name
        return $column['field'] ?? 'field_' . uniqid();
    }

    /**
     * Build a human-readable label for a column
     */
    private function buildColumnLabel(array $column): string
    {
        $label = $column['label'] ?? 'Column';

        $classification = $column['classification'] ??
            ($column['settings']['classification'] ?? 'simple');

        // Add classification indicator to help users understand column types
        if ($classification === ColumnClassification::AGGREGATE->value) {
            $function = $column['aggregate_function'] ?? '';
            if ($function) {
                $functionValue = $function instanceof BackedEnum ? $function->value : (string) $function;
                $function = strtoupper((string) $functionValue);
                $label = "{$function}({$label})";
            }
        } elseif ($classification === ColumnClassification::CALCULATED->value) {
            $label = "📊 {$label}";
        }

        // Add relationship prefix if exists (but not for aggregates as it's already in the label)
        if (! empty($column['relationship']) && $classification !== ColumnClassification::AGGREGATE->value) {
            return "{$column['relationship']}.{$label}";
        }

        return $label;
    }

    /**
     * Check if adding a calculated field would create a circular reference
     */
    private function wouldCreateCircularReference(array $calculatedColumn, ?string $currentField): bool
    {
        // If no current field, can't have circular reference
        if ($currentField === null) {
            return false;
        }

        // If the calculated column doesn't have an expression, it can't create a circular reference
        if (! isset($calculatedColumn['calculated_expression'])) {
            return false;
        }

        $expression = $calculatedColumn['calculated_expression'];

        // Check if the calculated column directly references the current field
        if (isset($expression['leftOperand']) &&
            $expression['leftOperandType'] === 'column' &&
            $expression['leftOperand'] === $currentField) {
            return true;
        }

        // TODO: Add deep circular reference checking if needed
        // This would recursively check if any referenced calculated fields reference this field
        return isset($expression['rightOperand']) &&
            $expression['rightOperandType'] === 'column' &&
            $expression['rightOperand'] === $currentField;
    }

    private function handleFormSubmission(array $data, Set $set, Get $get): void
    {
        try {

            $operation = $data['operation'] ?? CalculatedFieldOperation::ADD->value;

            // Ensure operation is a valid enum value
            if (! in_array($operation, array_column(CalculatedFieldOperation::cases(), 'value'), true)) {
                throw new InvalidArgumentException('Invalid operation: must be one of the supported operations');
            }

            $operationEnum = CalculatedFieldOperation::from($operation);
            $isDate = $operationEnum->isDateOperation();
            $isDateDiff = $operationEnum === CalculatedFieldOperation::DATE_DIFF;

            // Extract operands based on operation type
            if ($isDate) {
                // Date operations: left is always column
                $leftType = 'column';
                $leftOperand = $data['left_column'] ?? '';

                if ($isDateDiff) {
                    // DATE_DIFF: right is also column
                    $rightType = 'column';
                    $rightOperand = $data['right_column'] ?? '';
                } else {
                    // DATE_ADD/DATE_SUBTRACT: right is constant interval
                    $rightType = 'constant';
                    $rightOperand = $data['right_interval'] ?? '1';
                }
            } else {
                // Arithmetic operations: use type toggles
                $leftType = $data['left_type'] ?? 'constant';
                $leftOperand = $leftType === 'constant'
                    ? ($data['left_value'] ?? '0')
                    : ($data['left_column'] ?? '');

                $rightType = $data['right_type'] ?? 'constant';
                $rightOperand = $rightType === 'constant'
                    ? ($data['right_value'] ?? '0')
                    : ($data['right_column'] ?? '');
            }

            // Validate and ensure operands have values
            if ($leftOperand === null || $leftOperand === '') {
                if ($leftType === 'constant') {
                    $leftOperand = '0';
                } else {
                    throw new InvalidArgumentException('Left column is required when operand type is column');
                }
            }

            if ($rightOperand === null || $rightOperand === '') {
                if ($rightType === 'constant') {
                    $rightOperand = $isDate ? '1' : '0';
                } else {
                    throw new InvalidArgumentException('Right column is required when operand type is column');
                }
            }

            // Validate numeric values for constants
            if ($leftType === 'constant' && ! is_numeric($leftOperand)) {
                throw new InvalidArgumentException('Left value must be numeric');
            }

            if ($rightType === 'constant' && ! is_numeric($rightOperand)) {
                throw new InvalidArgumentException('Right value must be numeric');
            }

            if (in_array($operation, [CalculatedFieldOperation::DIVIDE->value, CalculatedFieldOperation::MODULO->value]) && ($rightType === 'constant' && (float) $rightOperand == 0)) {
                throw new InvalidArgumentException('Cannot divide or modulo by zero');
            }

            // Get labels for columns
            $leftLabel = null;
            $rightLabel = null;

            // Try to get columns from parent repeater for labels
            $allColumns = $this->getAllColumnsFromParent($get);
            $currentField = $get('field');
            $columnOptions = $this->buildColumnOptions($allColumns, $currentField);

            if ($leftType === 'column') {
                // Use the original label without function wrappers
                $leftLabel = $this->originalLabels[$leftOperand] ?? null;

                // If not found, try to find the column in allColumns and get its label
                if ($leftLabel === null) {
                    foreach ($allColumns as $col) {
                        $colKey = $this->buildColumnKey($col);
                        if ($colKey === $leftOperand) {
                            $leftLabel = $col['label'] ?? $leftOperand;

                            break;
                        }
                    }
                    // Fallback to operand if still not found
                    $leftLabel ??= $leftOperand;
                }

            }

            if ($rightType === 'column') {
                // Use the original label without function wrappers
                $rightLabel = $this->originalLabels[$rightOperand] ?? null;

                // If not found, try to find the column in allColumns and get its label
                if ($rightLabel === null) {
                    foreach ($allColumns as $col) {
                        $colKey = $this->buildColumnKey($col);
                        if ($colKey === $rightOperand) {
                            $rightLabel = $col['label'] ?? $rightOperand;

                            break;
                        }
                    }
                    // Fallback to operand if still not found
                    $rightLabel ??= $rightOperand;
                }

            }

            // Extract and validate dateUnit for date operations
            $dateUnit = null;
            if ($isDate) {
                $rawDateUnit = $data['date_unit'] ?? DateTimeUnit::DAYS->value;
                if (DateTimeUnit::tryFrom($rawDateUnit) === null) {
                    throw new InvalidArgumentException("Invalid date unit: {$rawDateUnit}");
                }
                $dateUnit = $rawDateUnit;
            }

            // Create the expression
            $expression = new CalculatedFieldExpression(
                leftOperand: (string) $leftOperand,
                operation: $operationEnum,
                rightOperand: (string) $rightOperand,
                leftOperandType: $leftType,
                rightOperandType: $rightType,
                leftOperandLabel: $leftLabel,
                rightOperandLabel: $rightLabel,
                dateUnit: $dateUnit
            );

            // Generate field name if not exists
            $fieldName = $get('field') ?: 'calculated_' . uniqid();

            // Set all the required data
            $set('field', $fieldName);
            $set('calculated_expression', $expression->toArray());

            // Auto-set output type based on operation
            if ($isDate) {
                $outputType = $isDateDiff
                    ? ColumnType::NUMBER->value
                    : ColumnType::DATE->value;
                $set('type', $outputType);
            } elseif (! $get('type')) {
                $set('type', 'decimal');
            }

            // Auto-generate label
            if (! $get('_has_modified_label')) {
                $set('label', $expression->toHumanReadable());
            }

            Notification::make()
                ->title(__('Success'))
                ->body(__('Calculated field configured successfully'))
                ->success()
                ->send();

        } catch (Throwable $e) {
            Log::error('Failed to configure calculated field', [
                'error' => $e->getMessage(),
                'data' => $data,
            ]);

            Notification::make()
                ->title(__('Error'))
                ->body(__('data-lens::data-lens.messages.error_occurred'))
                ->danger()
                ->send();
        }
    }

    private function getMountData(Get $get): array
    {
        $expression = $get('calculated_expression');

        if (! $expression) {
            return [
                'left_type' => 'constant',
                'right_type' => 'constant',
                'operation' => CalculatedFieldOperation::ADD->value,
                'left_value' => '0',
                'right_value' => '0',
                'left_column' => null,
                'right_column' => null,
                'date_unit' => null,
                'right_interval' => null,
            ];
        }

        $operation = $expression['operation'] ?? CalculatedFieldOperation::ADD->value;
        $isDate = $this->isDateOperation($operation);
        $isDateDiff = $this->isDateDiff($operation);

        // Determine the type and set the correct field
        $data = [
            'left_type' => $expression['leftOperandType'] ?? 'constant',
            'right_type' => $expression['rightOperandType'] ?? 'constant',
            'operation' => $operation,
            'date_unit' => $expression['dateUnit'] ?? null,
            'right_interval' => null,
        ];

        // Set left operand
        if ($isDate) {
            // Date operations: left is always a column
            $data['left_column'] = $expression['leftOperand'] ?? null;
            $data['left_value'] = '0';
        } elseif ($data['left_type'] === 'constant') {
            $data['left_value'] = $expression['leftOperand'] ?? '0';
            $data['left_column'] = null;
        } else {
            $data['left_column'] = $expression['leftOperand'] ?? null;
            $data['left_value'] = '0';
        }

        // Set right operand
        if ($isDate && ! $isDateDiff) {
            // DATE_ADD/DATE_SUBTRACT: right is constant interval
            $data['right_interval'] = $expression['rightOperand'] ?? '1';
            $data['right_column'] = null;
            $data['right_value'] = '0';
        } elseif ($isDateDiff) {
            // DATE_DIFF: right is column
            $data['right_column'] = $expression['rightOperand'] ?? null;
            $data['right_value'] = '0';
        } elseif ($data['right_type'] === 'constant') {
            $data['right_value'] = $expression['rightOperand'] ?? '0';
            $data['right_column'] = null;
        } else {
            $data['right_column'] = $expression['rightOperand'] ?? null;
            $data['right_value'] = '0';
        }

        return $data;
    }

    private function getEffectiveClassification(Get $get): string
    {
        $classification = $get('classification');
        $settings = $get('settings');

        if ($settings && isset($settings['classification'])) {
            $classification = $settings['classification'];
        }

        return $classification ?? ColumnClassification::SIMPLE->value;
    }
}
