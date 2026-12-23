<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Padmission\DataLens\Enums\ColumnClassification;

class RelationshipValidator
{
    private const AGGREGATE_RELATIONSHIP_TYPES = [
        HasMany::class,
        HasManyThrough::class,
        BelongsToMany::class,
        MorphMany::class,
        MorphToMany::class,
    ];

    public function __construct(private readonly ModelService $modelService) {}

    public function validateForClassification(
        string $relationship,
        string $dataModel,
        ColumnClassification $classification
    ): bool {
        return match ($classification) {
            ColumnClassification::AGGREGATE => $this->extendsAggregateRelationship($this->getRelationshipType($dataModel, $relationship)),
            ColumnClassification::SIMPLE => $this->isValidSimpleRelationship($relationship, $dataModel),
            // Calculated columns are expression-based and not bound to a relationship's
            // cardinality, so relationship classification never invalidates them.
            ColumnClassification::CALCULATED => true,
            // Fallback columns carry a relationship per source, so the column-level
            // relationship never invalidates them either.
            ColumnClassification::FALLBACK => true,
        };
    }

    private function isValidSimpleRelationship(string $relationship, string $dataModel): bool
    {
        if (str_contains($relationship, '.')) {
            return $this->isValidNestedSimpleRelationship($relationship, $dataModel);
        }

        $relationshipType = $this->modelService->getRelationshipType($dataModel, $relationship);
        if ($this->isEmptyValue($relationshipType)) {
            return false;
        }

        return ! $this->isAggregateRelationship($relationshipType);
    }

    private function isValidNestedSimpleRelationship(string $relationship, string $dataModel): bool
    {
        $segments = explode('.', $relationship);
        $currentModel = $dataModel;
        $lastSegmentIndex = count($segments) - 1;

        for ($i = 0; $i < $lastSegmentIndex; $i++) {
            $relationshipType = $this->modelService->getRelationshipType($currentModel, $segments[$i]);
            if ($this->isEmptyValue($relationshipType)) {
                return false;
            }

            $currentModel = $this->modelService->getClassFromRelationship($currentModel, $segments[$i]);
            if ($this->isEmptyValue($currentModel)) {
                return false;
            }
        }

        $relationshipType = $this->modelService->getRelationshipType($currentModel, $segments[$lastSegmentIndex]);

        return ! $this->isEmptyValue($relationshipType);
    }

    private function getRelationshipType(string $dataModel, string $relationship): ?string
    {
        if (! str_contains($relationship, '.')) {
            return $this->modelService->getRelationshipType($dataModel, $relationship);
        }

        $segments = explode('.', $relationship);
        $currentModel = $dataModel;
        $lastSegmentIndex = count($segments) - 1;

        for ($i = 0; $i < $lastSegmentIndex; $i++) {
            $currentModel = $this->modelService->getClassFromRelationship($currentModel, $segments[$i]);
            if ($this->isEmptyValue($currentModel)) {
                return null;
            }
        }

        return $this->modelService->getRelationshipType($currentModel, $segments[$lastSegmentIndex]);
    }

    // Reports already render an aggregate over an unaliased subclass, so editing keeps it too.
    // The simple arm stays exact: HasManyDeep extends HasManyThrough, and those simple columns load today.
    private function extendsAggregateRelationship(?string $relationshipType): bool
    {
        return $relationshipType !== null
            && collect(self::AGGREGATE_RELATIONSHIP_TYPES)->contains(fn (string $type): bool => is_a($relationshipType, $type, true));
    }

    private function isAggregateRelationship(?string $relationshipType): bool
    {
        return in_array($relationshipType, self::AGGREGATE_RELATIONSHIP_TYPES);
    }

    private function isEmptyValue(mixed $value): bool
    {
        return in_array($value, [null, '', '0'], true);
    }
}
