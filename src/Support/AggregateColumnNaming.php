<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumnConfiguration;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ModelService;
use Throwable;

/**
 * Single source of truth for an aggregate column's SQL alias.
 *
 * Laravel's withCount/withSum aliases default to relationship+function(+field),
 * so two COUNT columns on the same relationship overwrite each other. When a
 * report has more than one column that would share that default name, a
 * stable label slug (and, if needed, an occurrence index) is appended.
 * A report with a single aggregate per relationship keeps the historical name.
 */
class AggregateColumnNaming
{
    /**
     * @param  iterable<int, ColumnData|array<string, mixed>>  $siblings
     */
    public static function alias(ColumnData $column, iterable $siblings = []): string
    {
        return self::disambiguate(self::baseName($column), $column, $siblings);
    }

    /**
     * @param  iterable<int, ColumnData|array<string, mixed>>  $siblings
     */
    public static function disambiguate(string $base, ColumnData $column, iterable $siblings = []): string
    {
        $siblingList = self::aggregateSiblings($column, $siblings);
        $columnBase = self::baseName($column);
        $sameBase = $siblingList->filter(fn (ColumnData $candidate): bool => self::baseName($candidate) === $columnBase);

        if ($sameBase->count() <= 1) {
            return $base;
        }

        $fingerprinted = self::fingerprintedName($column, $base);
        $sameFingerprint = $sameBase->filter(
            fn (ColumnData $candidate): bool => self::fingerprintedName($candidate, $base) === $fingerprinted
        );

        if ($sameFingerprint->count() <= 1) {
            return self::sqlAlias($fingerprinted);
        }

        $index = 0;
        foreach ($sameFingerprint as $candidate) {
            $index++;
            if (self::isSameColumn($candidate, $column)) {
                break;
            }
        }

        return self::sqlAlias($fingerprinted . '_' . $index);
    }

    private static function sqlAlias(string $alias): string
    {
        return FallbackColumnNaming::sanitize($alias);
    }

    public static function aliasFromArray(array $column, iterable $siblingArrays = []): string
    {
        return self::alias(
            self::columnFromArray($column),
            collect($siblingArrays)->map(function (ColumnData | array $sibling): ?ColumnData {
                if ($sibling instanceof ColumnData) {
                    return $sibling;
                }

                try {
                    return self::columnFromArray($sibling);
                } catch (Throwable) {
                    return null;
                }
            })->filter()
        );
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private static function columnFromArray(array $column): ColumnData
    {
        $column['type'] ??= ColumnType::NUMBER->value;
        $column['label'] ??= (string) ($column['field'] ?? 'column');

        return ColumnData::from($column);
    }

    public static function baseName(ColumnData $column): string
    {
        if (ModelService::isCustomField($column->field) && $column->relationship) {
            return $column->getFullName();
        }

        if (! $column->aggregateFunction instanceof AggregateFunction || in_array($column->relationship, [null, '', '0'], true)) {
            return $column->field;
        }

        $pattern = AggregateColumnConfiguration::COLUMN_NAME_FORMATS[$column->aggregateFunction->value]
            ?? '{relationship}_{function}_{field}';

        $relationship = RelationshipPathSegment::relationOnlyPath($column->relationship);

        return strtr($pattern, [
            '{relationship}' => Str::snake($relationship),
            '{function}' => Str::snake($column->aggregateFunction->value),
            '{field}' => str_replace('.', '', $column->field),
        ]);
    }

    /**
     * @param  iterable<int, ColumnData|array<string, mixed>>  $siblings
     * @return Collection<int, ColumnData>
     */
    private static function aggregateSiblings(ColumnData $column, iterable $siblings): Collection
    {
        $siblingList = collect($siblings)
            ->map(function (ColumnData | array $sibling): ?ColumnData {
                if ($sibling instanceof ColumnData) {
                    return $sibling;
                }

                try {
                    return ColumnData::from($sibling);
                } catch (Throwable) {
                    return null;
                }
            })
            ->filter(fn (?ColumnData $candidate): bool => $candidate instanceof ColumnData
                && $candidate->aggregateFunction instanceof AggregateFunction)
            ->values();

        if ($siblingList->isEmpty()) {
            return collect([$column]);
        }

        return $siblingList;
    }

    private static function fingerprintedName(ColumnData $column, string $base): string
    {
        $fingerprint = self::fingerprint($column);

        return $fingerprint === '' ? $base : $base . '_' . $fingerprint;
    }

    private static function fingerprint(ColumnData $column): string
    {
        $slug = FallbackColumnNaming::sanitize(Str::snake(trim($column->label)));

        if ($slug !== '' && $slug !== '_') {
            return $slug;
        }

        $filters = self::effectiveFilters($column);

        if ($filters === []) {
            return '';
        }

        return substr(hash('sha256', (string) json_encode($filters)), 0, 8);
    }

    private static function effectiveFilters(ColumnData $column): mixed
    {
        return self::canonicalize($column->settings?->aggregateFilters ?? []);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = self::canonicalize($item);
        }

        if (array_is_list($normalized)) {
            return array_values($normalized);
        }

        ksort($normalized);

        return $normalized;
    }

    private static function isSameColumn(ColumnData $left, ColumnData $right): bool
    {
        return $left->relationship === $right->relationship
            && $left->aggregateFunction === $right->aggregateFunction
            && $left->field === $right->field
            && $left->label === $right->label
            && self::fingerprint($left) === self::fingerprint($right)
            && self::effectiveFilters($left) === self::effectiveFilters($right)
            && (ModelService::isCustomField($left->field) === ModelService::isCustomField($right->field));
    }
}
