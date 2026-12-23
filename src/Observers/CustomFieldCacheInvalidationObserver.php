<?php

declare(strict_types=1);

namespace Padmission\DataLens\Observers;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Filters\Table\Strategies\CustomFieldFilterStrategy;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\CustomFields;

class CustomFieldCacheInvalidationObserver
{
    public function created(Model $model): void
    {
        $this->clearCustomFieldCaches();
    }

    public function updated(Model $model): void
    {
        $this->clearCustomFieldCaches();
    }

    public function deleted(Model $model): void
    {
        $this->clearCustomFieldCaches();
    }

    private function clearCustomFieldCaches(): void
    {
        CacheManager::clear(CacheManager::TYPE_MODEL_FIELDS);
        CacheManager::clear(CacheManager::TYPE_CUSTOM_FIELD_OPTIONS);
        CacheManager::clear(CacheManager::TYPE_FILTER_TYPE);
        app()->forgetInstance(CustomFieldFilterStrategy::FIELD_ROWS_CACHE);
    }

    public static function registerForCustomFieldModels(): void
    {
        if (! Utils::integrationCustomFieldsEnabled()) {
            return;
        }

        if (! class_exists(CustomFields::class)) {
            return;
        }

        try {
            $observer = new static;
            $customFieldModel = CustomFields::customFieldModel();
            $sectionModel = CustomFields::sectionModel();

            if (class_exists($customFieldModel)) {
                $customFieldModel::observe($observer);
            }

            if (class_exists($sectionModel)) {
                $sectionModel::observe($observer);
            }
        } catch (Exception $e) {
            if (config('app.debug')) {
                logger()->warning('Data Lens custom field cache invalidation observer registration failed: ' . $e->getMessage());
            }
        }
    }
}
