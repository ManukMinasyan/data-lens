<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Support\CustomFieldTenantConstraint;
use Padmission\DataLens\Support\TenantColumnInspector;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\CustomFields;
use Relaticle\CustomFields\Facades\Entities;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Throwable;

class CustomFieldOptionsService
{
    private const int DEFAULT_LOOKUP_LIMIT = 20;

    private const int DEFAULT_TEXT_SUGGESTIONS_LIMIT = 20;

    private const int MAX_TEXT_SUGGESTIONS_LIMIT = 1000;

    /**
     * @return array<int|string, string>
     */
    public static function getOptions(Model | string $model, string $fieldName): array
    {
        if (! Utils::integrationCustomFieldsEnabled()) {
            return [];
        }

        if (! ModelService::isCustomField($fieldName)) {
            return [];
        }

        $modelClass = is_string($model) ? $model : $model::class;
        $normalizedFieldName = ModelService::normalizeCustomFieldName($fieldName);
        $cfTenantKey = CustomFieldTenantConstraint::currentTenantKey();
        $cacheKey = $modelClass . ':' . $normalizedFieldName . ($cfTenantKey !== null ? ':cf_tenant_' . $cfTenantKey : '');

        return CacheManager::remember(
            CacheManager::TYPE_CUSTOM_FIELD_OPTIONS,
            $cacheKey,
            fn (): array => self::resolveOptionsUncached($model, $fieldName)
        );
    }

    /**
     * Get distinct text values for a custom field (for datalist autocomplete)
     *
     * @return array<int, string>
     */
    public static function getTextSuggestions(
        Model | string $model,
        string $fieldName,
        ?string $searchTerm = null,
        int $limit = self::DEFAULT_TEXT_SUGGESTIONS_LIMIT
    ): array {
        $limit = self::clampLimit($limit);

        if (! Utils::integrationCustomFieldsEnabled()) {
            return [];
        }

        if (! ModelService::isCustomField($fieldName)) {
            return [];
        }

        $customField = self::resolveCustomField($model, $fieldName);
        if (! $customField instanceof Model) {
            return [];
        }

        $customFieldIds = self::resolveCustomFieldIds($model, $fieldName);

        return self::queryDistinctTextValues($model, $customField, $customFieldIds, $searchTerm, $limit);
    }

    /**
     * @param  array<int, int|string>  $customFieldIds
     * @return array<int, string>
     */
    private static function queryDistinctTextValues(
        Model | string $model,
        Model $customField,
        array $customFieldIds,
        ?string $searchTerm,
        int $limit
    ): array {
        try {
            $modelClass = is_string($model) ? $model : $model::class;

            // Get the value column for this custom field type
            $valueColumn = method_exists($customField, 'getValueColumn')
                ? $customField->getValueColumn()
                : 'text_value';

            // Get the CustomFieldValue model class from the package
            if (! class_exists(CustomFields::class)) {
                return [];
            }

            /** @var class-string<Model> $valueModelClass */
            $valueModelClass = CustomFields::valueModel();

            // Defensive fallback: getTextSuggestions() already confirmed
            // $customField resolved, so $customFieldIds should be non-empty
            // too; degrade to the single definition row rather than matching
            // nothing if it somehow isn't.
            $customFieldIds = $customFieldIds !== [] ? $customFieldIds : [$customField->getKey()];

            // Every field row sharing this code, not just the single
            // definition row above: sibling rows from cloned form versions
            // store a matching record's value under a different id.
            $valueModel = new $valueModelClass;
            $valueModel->setConnection($valueModel->getConnectionName() ?? DataLens::resolveConnectionFor(is_string($model) ? new $model : $model));

            $query = $valueModel->newQuery()
                ->whereIn('custom_field_id', $customFieldIds)
                ->where('entity_type', $modelClass)
                ->whereNotNull($valueColumn)
                ->where($valueColumn, '!=', '');

            if (! self::applyTenantScopeToQuery($query)) {
                return [];
            }

            if (! in_array($searchTerm, [null, '', '0'], true)) {
                $escapedTerm = self::escapeLikeWildcards($searchTerm);
                $query->where($valueColumn, 'LIKE', '%' . $escapedTerm . '%');
            }

            return $query
                ->distinct()
                ->orderBy($valueColumn)
                ->limit($limit)
                ->pluck($valueColumn)
                ->unique()
                ->values()
                ->toArray();
        } catch (Throwable $e) {
            Log::warning('Failed to get text suggestions for custom field: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return array<int|string, string>
     */
    private static function resolveOptionsUncached(Model | string $model, string $fieldName): array
    {
        $customField = self::resolveCustomField($model, $fieldName);

        if (! $customField instanceof Model) {
            return [];
        }

        $customFieldIds = self::resolveCustomFieldIds($model, $fieldName);

        return self::resolveOptions($customField, $customFieldIds);
    }

    private static function resolveCustomField(Model | string $model, string $fieldName): ?Model
    {
        $normalizedFieldName = ModelService::normalizeCustomFieldName($fieldName);
        $targetModel = self::resolveTargetModel($model, $normalizedFieldName);

        if (! $targetModel instanceof Model) {
            return null;
        }

        // Check if the model implements HasCustomFields interface
        if (! interface_exists(HasCustomFields::class) ||
            ! $targetModel instanceof HasCustomFields) {
            return null;
        }

        try {
            $customFieldCode = self::extractCustomFieldCode($normalizedFieldName);
            $customField = ModelService::getCustomField($targetModel, $customFieldCode);

            return $customField instanceof Model ? $customField : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, int|string>
     */
    private static function resolveCustomFieldIds(Model | string $model, string $fieldName): array
    {
        $normalizedFieldName = ModelService::normalizeCustomFieldName($fieldName);
        $targetModel = self::resolveTargetModel($model, $normalizedFieldName);

        if (! $targetModel instanceof Model) {
            return [];
        }

        if (! interface_exists(HasCustomFields::class) ||
            ! $targetModel instanceof HasCustomFields) {
            return [];
        }

        try {
            $customFieldCode = self::extractCustomFieldCode($normalizedFieldName);

            return ModelService::getCustomFieldIds($targetModel, $customFieldCode);
        } catch (Throwable) {
            return [];
        }
    }

    private static function resolveTargetModel(Model | string $model, string $normalizedFieldName): ?Model
    {
        /** @var Model $modelInstance */
        $modelInstance = is_string($model) ? new $model : $model;

        // Handle relationship prefix (e.g., "orders.custom_fields::category")
        if (str_contains($normalizedFieldName, '.custom_fields::')) {
            $parts = explode('.custom_fields::', $normalizedFieldName);
            $relationshipPath = $parts[0];

            /** @var class-string<Model>|null $relatedModelClass */
            $relatedModelClass = ModelService::getClassFromRelationship($modelInstance, $relationshipPath);
            if ($relatedModelClass === null) {
                return null;
            }

            return new $relatedModelClass;
        }

        return $modelInstance;
    }

    private static function extractCustomFieldCode(string $normalizedFieldName): string
    {
        if (str_contains($normalizedFieldName, '.custom_fields::')) {
            $parts = explode('.custom_fields::', $normalizedFieldName);

            return 'custom_fields::' . $parts[1];
        }

        return $normalizedFieldName;
    }

    /**
     * @param  array<int, int|string>  $customFieldIds
     * @return array<int|string, string>
     */
    private static function resolveOptions(Model $customField, array $customFieldIds): array
    {
        // Check if field uses lookup_type (dynamic options from another model)
        /** @var string|null $lookupType */
        $lookupType = $customField->getAttribute('lookup_type');

        if (! empty($lookupType)) {
            return self::resolveLookupOptions($lookupType);
        }

        // Use direct options from custom_field_options table
        return self::resolveDirectOptions($customField, $customFieldIds);
    }

    /**
     * Sibling field rows from cloned form versions each carry their own
     * custom_field_options rows, even when the option represents the same
     * real-world choice (e.g. both v1 and v2 define a "Rapid Rehousing"
     * option, each with its own id). Querying across every sibling id and
     * deduping by name — rather than loading only the single definition
     * row's own options — keeps the dropdown from silently hiding the
     * choices that live on sibling rows.
     *
     * @param  array<int, int|string>  $customFieldIds
     * @return array<int|string, string>
     */
    private static function resolveDirectOptions(Model $customField, array $customFieldIds): array
    {
        try {
            if (! class_exists(CustomFields::class)) {
                return [];
            }

            $customFieldIds = $customFieldIds !== [] ? $customFieldIds : [$customField->getKey()];

            /** @var class-string<Model> $optionModelClass */
            $optionModelClass = CustomFields::optionModel();

            /** @var Collection<int, Model> $options */
            $options = $optionModelClass::query()
                ->whereIn('custom_field_id', $customFieldIds)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            return $options
                ->filter(fn (Model $option): bool => ! in_array($option->getAttribute('name'), [null, ''], true))
                ->unique('name')
                ->pluck('name', 'id')
                ->all();
        } catch (Throwable $e) {
            Log::warning('Failed to resolve direct options for custom field: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Every option id (across every sibling field row sharing a code) whose
     * name matches one of $selectedIds' names — so a filter comparing a
     * selected option (which the UI only ever offers as one sibling's id,
     * see resolveDirectOptions()) can match records whose value was saved
     * against a different sibling's own option row for that same choice.
     *
     * Compares names via hydrated models (not a raw column pluck) so
     * encrypted option names are compared decrypted; if the field is
     * encrypted, matching sibling ciphertexts can't be found this way and
     * this degrades to returning $selectedIds unchanged.
     *
     * @param  array<int, int|string>  $customFieldIds
     * @param  array<int, int|string>  $selectedIds
     * @return array<int, int|string>
     */
    public static function expandOptionIdsAcrossSiblings(array $customFieldIds, array $selectedIds): array
    {
        if ($customFieldIds === [] || $selectedIds === [] || ! class_exists(CustomFields::class)) {
            return $selectedIds;
        }

        /** @var class-string<Model> $optionModelClass */
        $optionModelClass = CustomFields::optionModel();
        $keyName = (new $optionModelClass)->getKeyName();

        /** @var Collection<int, Model> $siblingOptions */
        $siblingOptions = $optionModelClass::query()
            ->whereIn('custom_field_id', $customFieldIds)
            ->get();

        $selectedNames = $siblingOptions
            ->whereIn($keyName, $selectedIds)
            ->pluck('name')
            ->filter(fn (?string $name): bool => ! in_array($name, [null, ''], true))
            ->unique();

        if ($selectedNames->isEmpty()) {
            return $selectedIds;
        }

        return $siblingOptions
            ->whereIn('name', $selectedNames)
            ->pluck($keyName)
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    private static function resolveLookupOptions(string $lookupType): array
    {
        // Check if Entities facade is available
        if (class_exists(Entities::class)) {
            return self::resolveLookupOptionsViaEntities($lookupType);
        }

        return self::resolveLookupOptionsLegacy($lookupType);
    }

    /**
     * @return array<int|string, string>
     */
    private static function resolveLookupOptionsViaEntities(string $lookupType): array
    {
        try {
            // Use dynamic invocation to avoid static analysis issues with optional package
            $entitiesFacade = Entities::class;
            /** @var Model|null $entity */
            $entity = $entitiesFacade::getEntity($lookupType);

            if ($entity === null) {
                Log::debug("No entity found for lookup type: {$lookupType}");

                return [];
            }

            $query = $entity->newQuery();
            if (! self::applyTenantScopeToQuery($query)) {
                return [];
            }

            $primaryAttribute = method_exists($entity, 'getPrimaryAttribute')
                ? $entity->getPrimaryAttribute()
                : 'name';

            return $query
                ->limit(self::DEFAULT_LOOKUP_LIMIT)
                ->pluck($primaryAttribute, 'id')
                ->toArray();
        } catch (Throwable $e) {
            Log::warning("Failed to resolve lookup options via Entities for {$lookupType}: " . $e->getMessage());

            return self::resolveLookupOptionsLegacy($lookupType);
        }
    }

    /**
     * @return array<int|string, string>
     */
    private static function resolveLookupOptionsLegacy(string $lookupType): array
    {
        try {
            $modelClass = Relation::getMorphedModel($lookupType) ?? $lookupType;

            if (! class_exists($modelClass)) {
                return [];
            }

            /** @var Model $model */
            $model = new $modelClass;
            $titleAttribute = method_exists($model, 'getRecordTitleAttribute')
                ? $model->getRecordTitleAttribute()
                : 'name';

            $query = $modelClass::query();
            if (! self::applyTenantScopeToQuery($query)) {
                return [];
            }

            return $query
                ->limit(self::DEFAULT_LOOKUP_LIMIT)
                ->pluck($titleAttribute, 'id')
                ->toArray();
        } catch (Throwable $e) {
            Log::warning("Failed to resolve legacy lookup options for {$lookupType}: " . $e->getMessage());

            return [];
        }
    }

    private static function applyTenantScopeToQuery(Builder $query): bool
    {
        if (! Utils::isTenantEnabled()) {
            return true;
        }

        $model = $query->getModel();

        if (! TenantColumnInspector::modelHasTenantColumn($model)) {
            return true;
        }

        $tenantId = TenantResolver::getTenantId();

        if ($tenantId === null) {
            return false;
        }

        $query->where($model->qualifyColumn(Utils::getTenantKeyName()), $tenantId);

        return true;
    }

    private static function clampLimit(int $limit): int
    {
        if ($limit <= 0 || $limit > self::MAX_TEXT_SUGGESTIONS_LIMIT) {
            return self::DEFAULT_TEXT_SUGGESTIONS_LIMIT;
        }

        return $limit;
    }

    private static function escapeLikeWildcards(string $value): string
    {
        return str_replace(['%', '_'], ['\\%', '\\_'], $value);
    }
}
