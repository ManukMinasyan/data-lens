<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Str;
use Padmission\DataLens\Services\CacheManager;
use Throwable;

class ModelLabelResolver
{
    public static function singular(string $modelClass): string
    {
        return self::resolve($modelClass, 'singular');
    }

    public static function plural(string $modelClass): string
    {
        return self::resolve($modelClass, 'plural');
    }

    private static function resolve(string $modelClass, string $variant): string
    {
        $panel = self::tryGetPanel();

        // Without a panel context we cannot honor host-app resource labels.
        // Return the humanized fallback uncached so a later request that does
        // have a panel context can still resolve the resource label.
        if (! $panel instanceof Panel) {
            return self::humanize($modelClass, $variant);
        }

        $cacheKey = "label:{$panel->getId()}:{$modelClass}:{$variant}";

        $cached = CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        $label = self::resolveFromResources($panel, $modelClass, $variant)
            ?? self::humanize($modelClass, $variant);

        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $cacheKey, $label);

        return $label;
    }

    private static function tryGetPanel(): ?Panel
    {
        try {
            $panel = Filament::getCurrentPanel();

            if ($panel !== null) {
                return $panel;
            }
        } catch (Throwable) {
        }

        try {
            return Filament::getDefaultPanel();
        } catch (Throwable) {
        }

        return null;
    }

    /**
     * A host app can point several resources at one model, e.g. a workflow screen
     * over the same table as the model's own resource. The picker should name the
     * model, so the resource named after it wins; otherwise the first match does.
     */
    private static function resolveFromResources(?Panel $panel, string $modelClass, string $variant): ?string
    {
        if (! $panel instanceof Panel) {
            return null;
        }

        $matchingResources = collect($panel->getResources())
            ->filter(fn (string $resourceClass): bool => class_exists($resourceClass) && $resourceClass::getModel() === $modelClass);

        $resourceClass = $matchingResources->first(
            fn (string $resourceClass): bool => class_basename($resourceClass) === class_basename($modelClass) . 'Resource'
        ) ?? $matchingResources->first();

        if ($resourceClass === null) {
            return null;
        }

        $label = $variant === 'singular'
            ? $resourceClass::getModelLabel()
            : $resourceClass::getPluralModelLabel();

        return self::normalizeResourceLabel($label);
    }

    /**
     * Filament's default model labels are all-lowercase (e.g. "property
     * manager"), which reads poorly in a standalone model picker. Title-case
     * those, while leaving labels that already carry intentional casing —
     * acronyms, brand names, translations — exactly as the host app defined them.
     */
    private static function normalizeResourceLabel(string $label): string
    {
        return $label === Str::lower($label)
            ? Str::headline($label)
            : $label;
    }

    private static function humanize(string $className, string $variant): string
    {
        $relativeClass = Str::after($className, 'App\\Models\\');
        $pathComponents = explode('\\', $relativeClass);
        $baseName = array_pop($pathComponents);

        $singular = Str::title(str_replace(['_', '.'], ' ', Str::snake($baseName)));

        $label = $variant === 'plural' ? Str::plural($singular) : $singular;

        if ($pathComponents !== []) {
            $subdirectory = implode('\\', $pathComponents);
            $label .= " ({$subdirectory})";
        }

        return $label;
    }
}
