<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form\Builders;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Columns\Form\ColumnValidationRules;
use Padmission\DataLens\Columns\Form\FormColumnsBuilder;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ColumnLabelGenerator;
use Padmission\DataLens\Services\ColumnTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Throwable;

/**
 * Specialized builder for form field components.
 */
readonly class FormFieldBuilder
{
    /**
     * Constructor with dependency injection
     */
    public function __construct(
        /**
         * Service dependencies
         */
        private ModelService $modelService,
        private ColumnTypeResolver $columnTypeResolver,
        private ColumnLabelGenerator $labelGenerator
    ) {}

    /**
     * Build the field selector component.
     *
     * @param  class-string<Model>|null  $modelClass  The model class
     */
    public function buildFieldSelector(?string $modelClass): Select
    {
        return Select::make(FormColumnsBuilder::FIELD_FIELD)
            ->options(fn (Get $get): array => $this->getFieldOptions($get, $modelClass))
            ->in(fn (Get $get): array => array_keys($this->getFieldOptions($get, $modelClass))) // Ensure selected field exists in the model
            ->rules(ColumnValidationRules::fieldRules())
            ->live()
            ->afterStateUpdated(function (Get $get, Set $set, $state) use ($modelClass): void {
                if (empty($state)) {
                    $this->resetDependentFields($set, keepField: true);

                    return;
                }

                $this->handleFieldSelection($get, $set, $state, $modelClass);
            })
            ->preload()
            ->required();
    }

    /**
     * Build the type selector component.
     */
    public function buildTypeSelector(): Select
    {
        return Select::make(FormColumnsBuilder::FIELD_TYPE)
            ->label(__('data-lens::data-lens.columns.display_as'))
            ->options(ColumnType::class)
            // No need for ->in() when using Rule::enum() in validation rules
            ->rules(ColumnValidationRules::typeRules())
            ->required();
    }

    /**
     * Reset dependent fields when primary selections change.
     *
     * @param  Set  $set  The Filament set function
     * @param  bool  $keepField  Whether to preserve the field value (true) or clear it (false)
     */
    public function resetDependentFields(Set $set, bool $keepField = false): void
    {
        if (! $keepField) {
            $set(FormColumnsBuilder::FIELD_FIELD, null);
        }

        $set(FormColumnsBuilder::FIELD_TYPE, null);
        $set(FormColumnsBuilder::FIELD_LABEL, null);
    }

    /**
     * Get field options based on the selected model and relationship
     *
     * @param  Get  $get  The Filament get function
     * @param  class-string<Model>|null  $modelClass  The model class
     * @return array<string, string> The field options
     */
    private function getFieldOptions(Get $get, ?string $modelClass): array
    {
        $actualModelClass = $modelClass ?? $get(FormColumnsBuilder::FIELD_DATA_MODEL);

        if (empty($actualModelClass)) {
            return [];
        }

        $relationship = $get(FormColumnsBuilder::FIELD_RELATIONSHIP);

        if ($relationship) {
            return $this->getRelatedModelFields($actualModelClass, $relationship);
        }

        return $this->getBaseModelFields($actualModelClass);
    }

    /**
     * Get fields for a related model
     *
     * @param  class-string<Model>  $baseModelClass  The base model class
     * @param  string  $relationship  The relationship path
     * @return array<string, string> The field options
     */
    private function getRelatedModelFields(string $baseModelClass, string $relationship): array
    {
        try {
            $relatedModel = $this->modelService->getClassFromRelationship($baseModelClass, $relationship);

            if (in_array($relatedModel, [null, '', '0'], true)) {
                return [];
            }

            return $this->modelService->getModelFields($relatedModel);
        } catch (Throwable $e) {
            Log::warning("Failed to get fields for relationship {$relationship}: {$e->getMessage()}", [
                'exception' => $e,
                'base_model' => $baseModelClass,
            ]);

            return [];
        }
    }

    /**
     * Get fields for the base model
     *
     * @param  class-string<Model>  $modelClass  The model class
     * @return array<string, string> The field options
     */
    private function getBaseModelFields(string $modelClass): array
    {
        try {
            return $this->modelService->getModelFields($modelClass);
        } catch (Throwable $e) {
            Log::warning("Failed to get fields for model {$modelClass}: {$e->getMessage()}", [
                'exception' => $e,
            ]);

            return [];
        }
    }

    /**
     * Handle field selection logic including determining appropriate type and label.
     *
     * @param  mixed  $state  The selected field value
     * @param  class-string<Model>|null  $modelClass  The model class
     */
    private function handleFieldSelection(Get $get, Set $set, mixed $state, ?string $modelClass): void
    {
        if (! is_string($state) || ($state === '' || $state === '0')) {
            return;
        }

        $baseModelClass = $modelClass ?? $get(FormColumnsBuilder::FIELD_DATA_MODEL);

        if (empty($baseModelClass)) {
            return;
        }

        // Only auto-update label if not manually modified by user
        if (! $get('_has_modified_label')) {
            $this->updateLabelForField($get, $set, $state);
        }

        // Get the target model class based on relationship
        $modelClassToCheck = $this->getTargetModelClass($get, $baseModelClass);

        if ($modelClassToCheck === '0') {
            return;
        }

        // Resolve the appropriate column type
        $this->resolveColumnType($set, $modelClassToCheck, $state);
    }

    /**
     * Get the target model class based on the relationship selection
     *
     * @param  Get  $get  The Filament get function
     * @param  class-string<Model>  $baseModelClass  The base model class
     * @return class-string<Model> The target model class
     */
    private function getTargetModelClass(Get $get, string $baseModelClass): string
    {
        $relationshipPath = $get(FormColumnsBuilder::FIELD_RELATIONSHIP);

        if (! $relationshipPath) {
            return $baseModelClass;
        }

        try {
            $modelClassToCheck = $this->modelService->getClassFromRelationship($baseModelClass, $relationshipPath);

            return in_array($modelClassToCheck, [null, '', '0'], true) ? $baseModelClass : $modelClassToCheck;
        } catch (Throwable $e) {
            Log::warning("Failed to get related model for relationship {$relationshipPath}: {$e->getMessage()}", [
                'exception' => $e,
                'base_model' => $baseModelClass,
            ]);

            return $baseModelClass;
        }
    }

    /**
     * Resolve and set the column type
     *
     * @param  Set  $set  The Filament set function
     * @param  class-string<Model>  $modelClass  The model class
     * @param  string  $fieldName  The field name
     */
    private function resolveColumnType(Set $set, string $modelClass, string $fieldName): void
    {
        try {
            $modelInstance = new $modelClass;
            $columnType = $this->columnTypeResolver->resolve($modelInstance, $fieldName)->value;
            $set(FormColumnsBuilder::FIELD_TYPE, $columnType);
        } catch (Throwable $e) {
            Log::warning("Failed to resolve column type: {$e->getMessage()}", [
                'exception' => $e,
                'model_class' => $modelClass,
                'field_name' => $fieldName,
            ]);
        }
    }

    /**
     * Update the label for the field based on column type (regular or aggregate).
     */
    private function updateLabelForField(Get $get, Set $set, string $fieldName): void
    {
        $classification = $this->getEffectiveClassification($get);
        $aggregateFunction = $get(FormColumnsBuilder::FIELD_AGGREGATE_FUNCTION);
        $relationship = $get(FormColumnsBuilder::FIELD_RELATIONSHIP);

        // For aggregate columns with function and relationship, use smart labeling
        if ($classification === ColumnClassification::AGGREGATE->value &&
            $aggregateFunction &&
            $relationship) {

            $humanReadableLabel = $this->generateHumanReadableLabel($aggregateFunction, $relationship, $fieldName);
            $set(FormColumnsBuilder::FIELD_LABEL, $humanReadableLabel);
        } else {
            // For regular columns, use simple field label
            $fieldLabel = $this->modelService->createLabelFromColumn($fieldName);
            $set(FormColumnsBuilder::FIELD_LABEL, $fieldLabel);
        }
    }

    /**
     * Get the effective classification from state.
     */
    private function getEffectiveClassification(Get $get): string
    {
        $classification = $get(FormColumnsBuilder::FIELD_CLASSIFICATION);
        $settings = $get('settings');

        // If settings has classification, it takes precedence
        if ($settings && isset($settings['classification'])) {
            $classification = $settings['classification'];
        }

        return $classification ?? ColumnClassification::SIMPLE->value;
    }

    /**
     * Generate a human-readable label for aggregate columns.
     */
    private function generateHumanReadableLabel(string | AggregateFunction $aggregateFunction, string $relationship, string $field): string
    {
        $aggregateFunctionEnum = $aggregateFunction instanceof AggregateFunction
            ? $aggregateFunction
            : AggregateFunction::from($aggregateFunction);

        return $this->labelGenerator->generateForAggregate(
            $aggregateFunctionEnum,
            $relationship,
            $field
        );
    }
}
