<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Filters\Builder\FilterTree;

class FilterTreeConverter
{
    /**
     * @param  array<string, mixed>  $builderTree
     * @return array<int, FilterGroupData>
     */
    public function toStorage(array $builderTree): array
    {
        $groups = FilterTree::from($builderTree['filters'] ?? [], null)->groups;

        return array_map(FilterGroupData::from(...), $groups);
    }

    /**
     * @param  array<int, FilterGroupData|array<string, mixed>>  $groups
     * @return array{filters: array<int, array<string, mixed>>}
     */
    public function toBuilderTree(array $groups): array
    {
        $arrays = array_map(
            fn (FilterGroupData | array $group): array => $group instanceof FilterGroupData
                ? json_decode($group->toJson(), true, flags: JSON_THROW_ON_ERROR)
                : $group,
            $groups,
        );

        return ['filters' => FilterTree::from($arrays, null)->groups];
    }
}
