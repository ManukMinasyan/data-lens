<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Data\FallbackSourceData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;

/**
 * Compiles an ordered source list into a COALESCE expression.
 *
 * Sources are emitted in the order the user arranged them; the first one that
 * is not NULL wins. When treatBlankAsMissing is set, text sources are wrapped
 * in NULLIF(TRIM(x), '') so that an empty string counts as missing — which is
 * what "blank" means to a report reader, and what plain COALESCE does not do.
 */
class FallbackExpressionCompiler
{
    private const string DRIVER_MYSQL = 'mysql';

    private const string DRIVER_MARIADB = 'mariadb';

    private const string DRIVER_PGSQL = 'pgsql';

    private const string DRIVER_SQLITE = 'sqlite';

    public static function compile(
        FallbackDefinition $definition,
        Model $baseModel,
        ColumnType $outputType,
        ?string $driver = null,
    ): CompiledExpression {
        $driver = self::normalizeDriver($driver);

        $branches = [];
        $bindings = [];

        foreach ($definition->sources as $source) {
            $branch = self::compileSource($source, $baseModel);

            if (! $branch instanceof CompiledExpression) {
                continue;
            }

            $sql = self::applyBlankHandling($branch->sql, $source, $definition, $outputType, $driver);

            $branches[] = $sql;
            $bindings = [...$bindings, ...$branch->bindings];
        }

        if ($branches === []) {
            return CompiledExpression::null();
        }

        // SQLite rejects a one-argument COALESCE outright, and it is pointless
        // on the drivers that tolerate it. One branch is not only what a
        // single-source column compiles to — a longer chain lands here too once
        // its other sources drop out (custom fields with the integration off, a
        // deleted field, a refused relationship).
        if (count($branches) === 1) {
            return new CompiledExpression($branches[0], $bindings);
        }

        return new CompiledExpression('COALESCE(' . implode(', ', $branches) . ')', $bindings);
    }

    /**
     * Sources the compiler cannot resolve against this model.
     *
     * A source that will not compile is skipped at query time, which changes
     * what the column means without saying so. Callers use this to tell the
     * report author while they are still editing.
     *
     * @return array<int, FallbackSourceData>
     */
    public static function unresolvableSources(FallbackDefinition $definition, Model $baseModel): array
    {
        $unresolvable = [];

        foreach ($definition->sources as $source) {
            if (! self::compileSource($source, $baseModel) instanceof CompiledExpression) {
                $unresolvable[] = $source;
            }
        }

        return $unresolvable;
    }

    private static function compileSource(FallbackSourceData $source, Model $baseModel): ?CompiledExpression
    {
        if ($source->isLiteral()) {
            if ($source->literal === null || $source->literal === '') {
                return null;
            }

            return new CompiledExpression('?', [$source->literal]);
        }

        if ($source->field === null || $source->field === '') {
            return null;
        }

        if ($source->isCustomField()) {
            if ($source->relationship !== null && $source->relationship !== '' && ! ModelService::isRelationshipAllowed($baseModel, $source->relationship)) {
                return null;
            }

            return CustomFieldExpressionCompiler::compile($baseModel, $source->field, $source->relationship);
        }

        if ($source->relationship !== null && $source->relationship !== '') {
            return RelationColumnExpressionCompiler::compile($baseModel, $source->relationship, $source->field);
        }

        if (! ModelService::isFieldAllowed($baseModel, $source->field)) {
            return null;
        }

        return new CompiledExpression(
            SafeIdentifierEscaper::buildColumnReference($source->field, $baseModel->getTable()),
        );
    }

    /**
     * Only text branches get the blank wrapper. Postgres raises an error for
     * TRIM() over a non-text column, so this must be type-gated rather than
     * applied unconditionally.
     */
    private static function applyBlankHandling(
        string $sql,
        FallbackSourceData $source,
        FallbackDefinition $definition,
        ColumnType $outputType,
        string $driver,
    ): string {
        if (! $definition->treatBlankAsMissing) {
            return $sql;
        }

        if (! self::isTextual($outputType)) {
            return $sql;
        }

        if ($source->isLiteral()) {
            return $sql;
        }

        if ($driver === self::DRIVER_PGSQL) {
            return "NULLIF(TRIM(({$sql})::text), '')";
        }

        return "NULLIF(TRIM({$sql}), '')";
    }

    private static function isTextual(ColumnType $type): bool
    {
        return match ($type) {
            ColumnType::TEXT, ColumnType::BADGE => true,
            ColumnType::NUMBER, ColumnType::DATE, ColumnType::DATE_TIME,
            ColumnType::MONEY, ColumnType::BOOLEAN => false,
        };
    }

    private static function normalizeDriver(?string $driver): string
    {
        return match (strtolower((string) $driver)) {
            self::DRIVER_PGSQL, 'postgres', 'postgresql' => self::DRIVER_PGSQL,
            self::DRIVER_SQLITE => self::DRIVER_SQLITE,
            self::DRIVER_MARIADB => self::DRIVER_MYSQL,
            default => self::DRIVER_MYSQL,
        };
    }
}
