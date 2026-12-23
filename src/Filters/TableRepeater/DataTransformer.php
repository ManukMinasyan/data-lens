<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Exception;
use Spatie\LaravelData\Contracts\BaseData;

class DataTransformer
{
    /**
     * Transform filter data for Livewire compatibility
     *
     * Converts complex nested array structure with Data objects to simple arrays
     * that Livewire can serialize without losing data integrity.
     */
    public static function transformForLivewire(mixed $data): array
    {
        try {
            if ($data === null || $data === []) {
                return [];
            }

            // Use Laravel's collect helper to handle the transformation
            return collect($data)->map(function ($item) {
                // If it's a Data object, convert to array recursively
                if ($item instanceof BaseData) {
                    $array = self::convertDataObjectToArray($item);

                    return self::splitArrayValues($array);
                }

                // If it's already an array, process it recursively
                if (is_array($item)) {
                    $processed = self::processArrayRecursively($item);

                    return self::splitArrayValues($processed);
                }

                return $item;
            })->all();
        } catch (Exception $e) {
            report($e);

            return [];
        }
    }

    /**
     * Transform filter data for database storage
     *
     * Merges value_array back into value field for proper database storage
     */
    public static function transformForDatabase(mixed $data): array
    {
        try {
            if ($data === null || $data === []) {
                return [];
            }

            return collect($data)
                ->filter(fn ($item): bool => self::hasExpressions($item))
                ->map(function ($item) {
                    if (is_array($item)) {
                        $item['type'] ??= 'filter_group';

                        return self::mergeArrayValues($item);
                    }

                    return $item;
                })
                ->values()
                ->all();
        } catch (Exception $e) {
            report($e);

            return [];
        }
    }

    /**
     * Transform stored filter data for form hydration.
     *
     * Database format stores multi-select values on `value`. The filter
     * Builder form reads `value_array` and `select_value`, so both must be
     * populated when reopening Aggregate Configuration.
     */
    public static function transformForForm(mixed $data): array
    {
        return collect(self::transformForLivewire($data))
            ->map(function ($item) {
                if (! is_array($item)) {
                    return $item;
                }

                return self::hydrateSelectValues($item);
            })
            ->all();
    }

    private static function hasExpressions(mixed $item): bool
    {
        if (! is_array($item)) {
            return false;
        }

        $expressions = $item['data']['expressions'] ?? [];

        return is_array($expressions) && $expressions !== [];
    }

    /**
     * Split array values into separate value_array field for form compatibility
     *
     * Transforms data from database format (value can be array) to form format
     * (value_array for arrays, value for scalars)
     */
    private static function splitArrayValues(array $data): array
    {
        if (isset($data['data']['expressions']) && is_array($data['data']['expressions'])) {
            $data['data']['expressions'] = array_map(function (array $expression): array {
                if (isset($expression['data']['value']) && is_array($expression['data']['value'])) {
                    $expression['data']['value_array'] = $expression['data']['value'];
                    $expression['data']['value'] = null;
                }

                return $expression;
            }, $data['data']['expressions']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function hydrateSelectValues(array $data): array
    {
        if (! isset($data['data']['expressions']) || ! is_array($data['data']['expressions'])) {
            return $data;
        }

        $data['data']['expressions'] = array_map(function (array $expression): array {
            $operator = $expression['data']['operator'] ?? null;
            $arrayValue = $expression['data']['value_array'] ?? null;
            $value = $expression['data']['value'] ?? null;
            $isMultiSelect = in_array($operator, ['in', 'not_in'], true);

            if ($isMultiSelect) {
                $selected = (is_array($arrayValue) && $arrayValue !== [])
                    ? $arrayValue
                    : (is_array($value) ? $value : []);

                if ($selected !== []) {
                    $expression['data']['value_array'] = $selected;
                    $expression['data']['select_value'] = $selected;
                    $expression['data']['value'] = null;
                }
            } elseif (! in_array($value, [null, '', []], true)) {
                $expression['data']['select_value'] = $value;
            }

            if (isset($expression['data']['fields']) && is_array($expression['data']['fields'])) {
                $expression['data']['fields'] = array_map(function ($field) {
                    if (! is_array($field)) {
                        return $field;
                    }

                    return self::hydrateSelectValues(['data' => ['expressions' => [$field]]])['data']['expressions'][0];
                }, $expression['data']['fields']);
            }

            return $expression;
        }, $data['data']['expressions']);

        return $data;
    }

    /**
     * Merge value_array back into value field for database storage
     *
     * Transforms data from form format (value_array for arrays) to database format
     * (value can be array or scalar)
     */
    private static function mergeArrayValues(array $data): array
    {
        if (isset($data['data']['expressions']) && is_array($data['data']['expressions'])) {
            $data['data']['expressions'] = array_map(function (array $expression): array {
                if (isset($expression['data']['fields']) && is_array($expression['data']['fields'])) {
                    $expression['data']['fields'] = array_map(function ($field) {
                        if (! is_array($field)) {
                            return $field;
                        }

                        return self::mergeArrayValues(['data' => ['expressions' => [$field]]])['data']['expressions'][0];
                    }, $expression['data']['fields']);
                }

                if (isset($expression['data']['value_array']) && is_array($expression['data']['value_array']) && $expression['data']['value_array'] !== []) {
                    $expression['data']['value'] = $expression['data']['value_array'];
                    unset($expression['data']['value_array']);
                } else {
                    unset($expression['data']['value_array']);
                }

                return $expression;
            }, $data['data']['expressions']);
        }

        return $data;
    }

    private static function convertDataObjectToArray(BaseData $dataObject): array
    {
        $array = $dataObject->toArray();

        return self::processArrayRecursively($array);
    }

    private static function processArrayRecursively(array $array): array
    {
        return collect($array)->map(function ($value) {
            if ($value instanceof BaseData) {
                return self::convertDataObjectToArray($value);
            }

            if (is_array($value)) {
                return self::processArrayRecursively($value);
            }

            // Handle collections
            if (is_iterable($value) && ! is_string($value)) {
                return collect($value)->map(function ($item) {
                    if ($item instanceof BaseData) {
                        return self::convertDataObjectToArray($item);
                    }
                    if (is_array($item)) {
                        return self::processArrayRecursively($item);
                    }

                    return $item;
                })->all();
            }

            return $value;
        })->all();
    }
}
