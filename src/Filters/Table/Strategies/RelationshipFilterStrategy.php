<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Filters\Table\FilterContext;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Spatie\LaravelData\Support\DataConfig;

class RelationshipFilterStrategy implements FilterStrategyInterface
{
    /**
     * Apply relationship filter to the query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        if (! $filter instanceof RelationshipExpression) {
            return $query;
        }

        // Get the relationship path using the dedicated method if available
        if (method_exists($filter, 'getFullRelationshipPath')) {
            $relationship = $filter->getFullRelationshipPath();
        } else {
            // Legacy fallback
            $relationship = $filter->data->relationship;

            // For backward compatibility, check if we have the new multi-level structure
            if (in_array($relationship, [null, '', '0'], true)) {
                $parentRelationship = $filter->data->parent_relationship ?? null;
                $childRelationship = $filter->data->child_relationship ?? null;
                $thirdLevelRelationship = $filter->data->third_level_relationship ?? null;

                if (! in_array($parentRelationship, [null, '', '0'], true)) {
                    $relationship = $parentRelationship;

                    if (! in_array($childRelationship, [null, '', '0'], true)) {
                        $relationship .= '.' . $childRelationship;

                        if (! in_array($thirdLevelRelationship, [null, '', '0'], true)) {
                            $relationship .= '.' . $thirdLevelRelationship;
                        }
                    }
                }
            }
        }

        if (in_array($relationship, [null, '', '0'], true)) {
            return $query;
        }

        $type = $filter->data->condition_type ?? 'has';
        $fields = $filter->data->fields;

        // Convert array fields to FilterExpression objects if needed
        if ($fields !== []) {
            $dataConfig = app(DataConfig::class);
            $fields = collect($fields)->map(function ($field) use ($dataConfig) {
                if ($field instanceof FilterExpression) {
                    return $field;
                }
                // Convert array to FilterExpression strictly via the registered morphMap
                if (is_array($field) && isset($field['type']) && is_string($field['type'])) {
                    $concreteClass = $dataConfig->morphMap->getMorphedDataClass($field['type']);
                    if (is_string($concreteClass) && is_subclass_of($concreteClass, FilterExpression::class)) {
                        return $concreteClass::from($field);
                    }

                    return null;
                }

                return $field;
            })->filter()->values()->all();
        }

        // Get related model class
        $relatedModel = ModelService::getClassFromRelationship($baseModel, $relationship);

        if (in_array($relatedModel, [null, '', '0'], true)) {
            $firstSegment = RelationshipPathSegment::segments($relationship)[0] ?? null;
            $firstMorphTarget = $firstSegment !== null ? RelationshipPathSegment::morphTarget($firstSegment) : null;

            // Skipping a refused path (DataLens model or disallowed morph target) would widen the report to every row.
            if (
                ModelService::reachesDataLensModel($baseModel, $relationship)
                || ($firstMorphTarget !== null && ! MorphTargetResolver::isAllowedTarget($baseModel, RelationshipPathSegment::relation($firstSegment), $firstMorphTarget))
            ) {
                return $query->whereRaw('1 = 0');
            }

            return $query;
        }

        // Create a filter context for nested conditions
        $filterContext = new FilterContext;

        // Parse the relationship path: for MorphTo branches, the first segment
        // is split out so we can pass the type constraint through
        // whereHasMorph; any remaining segments are traversed inside the
        // closure with a nested whereHas so a path like
        // 'payeeable@Agency.country' filters on Agency rows whose country
        // matches, not on every Agency row.
        $segments = RelationshipPathSegment::segments($relationship);
        $firstSegment = $segments[0] ?? null;
        $firstMorphTarget = $firstSegment !== null ? RelationshipPathSegment::morphTarget($firstSegment) : null;

        $remainingPath = count($segments) > 1
            ? RelationshipPathSegment::relationOnlyPath(implode('.', array_slice($segments, 1)))
            : null;

        $applyFieldFilters = function (Builder $fieldQuery) use ($fields, $relatedModel, $filterContext): void {
            foreach ($fields as $field) {
                $fieldQuery = $filterContext->applyFilter(
                    $fieldQuery,
                    $field,
                    $relatedModel,
                    $fieldQuery->getModel()->getTable(),
                );
            }
        };

        $closure = function (Builder $nestedQuery) use ($remainingPath, $applyFieldFilters): void {
            if ($remainingPath !== null && $remainingPath !== '') {
                $nestedQuery->whereHas($remainingPath, $applyFieldFilters);

                return;
            }

            $applyFieldFilters($nestedQuery);
        };

        if ($firstMorphTarget !== null) {
            $morphRelation = RelationshipPathSegment::relation($firstSegment);

            if (! MorphTargetResolver::isAllowedTarget($baseModel, $morphRelation, $firstMorphTarget)) {
                return $query->whereRaw('1 = 0');
            }

            return $type === 'has'
                ? $query->whereHasMorph($morphRelation, [$firstMorphTarget], $closure)
                : $query->whereDoesntHaveMorph($morphRelation, [$firstMorphTarget], $closure);
        }

        $bareRelationship = RelationshipPathSegment::relationOnlyPath($relationship);

        // whereHas() walks the full dotted path to the leaf model, so field
        // filters apply directly to the leaf-scoped builder. The $remainingPath
        // closure is only correct for the morph branch above, where
        // whereHasMorph() consumes just the first segment and leaves the rest.
        return $type === 'has'
            ? $query->whereHas($bareRelationship, $applyFieldFilters)
            : $query->whereDoesntHave($bareRelationship, $applyFieldFilters);
    }
}
