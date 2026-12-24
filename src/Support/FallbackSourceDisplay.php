<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Padmission\DataLens\Services\EnumService;
use Padmission\DataLens\Services\ModelService;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Throwable;

/**
 * Makes a fallback source show what a normal column over the same field shows.
 *
 * A fallback resolves in SQL and may mix sources, so nothing after the query knows
 * which source a value came from. Stored keys are therefore turned into their labels
 * inside the branch they belong to, which keeps the table, exports, search and
 * summaries on one value. A field PHP has to decode has no such form in SQL.
 */
class FallbackSourceDisplay
{
    private const array PLAIN_CASTS = [
        'int', 'integer', 'real', 'float', 'double', 'decimal', 'string', 'hashed', 'bool', 'boolean',
        'date', 'datetime', 'custom_datetime', 'immutable_date', 'immutable_datetime', 'immutable_custom_datetime',
    ];

    /**
     * The given fields a fallback can show as a normal column does.
     *
     * @param  array<int, string>  $fields
     * @return array<int, string>
     */
    public static function displayableFields(string $modelClass, array $fields): array
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return [];
        }

        $model = app($modelClass);
        $modelFields = ModelService::getModelFields($modelClass);
        $customFields = self::customFields($model, array_filter($fields, ModelService::isCustomField(...)));

        return array_values(array_filter($fields, fn (string $field): bool => match (true) {
            ! ModelService::isFieldAllowed($modelClass, $field) => false,
            ModelService::isVirtualColumn($field) => FallbackExpressionCompiler::virtualColumnSql($model, $field) !== null,
            ModelService::isCustomField($field) => self::canDisplayCustomField($customFields->get(self::customFieldCode($field))),
            default => array_key_exists($field, $modelFields) && self::canDisplayColumn($model, $field),
        }));
    }

    /**
     * Wrap a compiled source so that a stored key reads as its label.
     */
    public static function withLabels(CompiledExpression $source, Model $owner, string $field, bool $isPostgres): CompiledExpression
    {
        if (ModelService::isVirtualColumn($field)) {
            return $source;
        }

        if (ModelService::isCustomField($field)) {
            return self::withOptionNames($source, $owner, $field, $isPostgres);
        }

        if (EnumService::castsToEnum($owner, $field)) {
            return self::caseOver($source, self::enumLabels((string) EnumService::getEnumClass($owner, $field)), $isPostgres);
        }

        if (in_array(self::castName($owner, $field), ['bool', 'boolean'], true)) {
            $yes = __('data-lens::data-lens.yes');
            $no = __('data-lens::data-lens.no');

            // Postgres prints a boolean as a word, and an integer column with this cast as a digit.
            return self::caseOver($source, [
                [1, $yes], [0, $no],
                ...($isPostgres ? [['true', $yes], ['false', $no]] : []),
            ], $isPostgres);
        }

        return $source;
    }

    private static function canDisplayColumn(Model $model, string $field): bool
    {
        if ($model->hasGetMutator($field) || $model->hasAttributeGetMutator($field)) {
            return false;
        }

        $cast = self::castName($model, $field);

        return $cast === null || in_array($cast, self::PLAIN_CASTS, true) || EnumService::castsToEnum($model, $field);
    }

    private static function castName(Model $model, string $field): ?string
    {
        $cast = $model->getCasts()[$field] ?? null;

        return $cast === null ? null : strtolower(Str::before((string) $cast, ':'));
    }

    /**
     * Copies of one field share a code, and a record may hold its value on any of them.
     *
     * @param  Collection<int, mixed>|null  $versions
     */
    private static function canDisplayCustomField(?Collection $versions): bool
    {
        return $versions instanceof Collection && $versions->every(
            fn (mixed $customField): bool => $customField->typeData !== null
                && ! $customField->settings?->encrypted
                && ! $customField->isMultiChoiceField()
                && (! $customField->isChoiceField() || blank($customField->lookup_type)),
        );
    }

    private static function withOptionNames(CompiledExpression $source, Model $owner, string $field, bool $isPostgres): CompiledExpression
    {
        $code = self::customFieldCode($field);
        $versions = self::customFields($owner, [$field], ['options'])->get($code);

        if (! self::canDisplayCustomField($versions)
            || ! $versions->every(fn (mixed $customField): bool => $customField->isChoiceField() && ! $customField->typeData->acceptsArbitraryValues)) {
            return $source;
        }

        $names = $versions
            ->flatMap(fn (mixed $customField): Collection => $customField->options)
            ->map(fn (mixed $option): array => [$option->getKey(), (string) $option->name])
            ->all();

        // A normal column shows nothing for an option that was removed, so the next source answers.
        return self::caseOver($source, $names, $isPostgres, keepsUnknown: false);
    }

    /**
     * @param  array<int, string>  $fields
     * @param  array<int, string>  $with
     * @return Collection<string, Collection<int, mixed>>
     */
    private static function customFields(Model $model, array $fields, array $with = []): Collection
    {
        if ($fields === [] || ! Utils::integrationCustomFieldsEnabled() || ! $model instanceof HasCustomFields) {
            return collect();
        }

        return $model->customFields()
            ->whereIn('code', array_map(self::customFieldCode(...), $fields))
            ->with($with)
            ->get()
            ->toBase()
            ->groupBy('code');
    }

    private static function customFieldCode(string $field): string
    {
        return Str::after(ModelService::normalizeCustomFieldName($field), 'custom_fields::');
    }

    /**
     * @return array<int, array{0: int|string, 1: string}>
     */
    private static function enumLabels(string $enumClass): array
    {
        $labels = [];

        foreach ($enumClass::cases() as $case) {
            try {
                $labels[] = [$case instanceof BackedEnum ? $case->value : $case->name, EnumService::getEnumLabel($case)];
            } catch (Throwable) {
                // A case without a plain text label keeps its stored value.
                continue;
            }
        }

        return $labels;
    }

    /**
     * @param  array<int, array{0: int|string, 1: string}>  $labels  stored value and label pairs
     */
    private static function caseOver(CompiledExpression $source, array $labels, bool $isPostgres, bool $keepsUnknown = true): CompiledExpression
    {
        if ($labels === []) {
            return $keepsUnknown ? $source : CompiledExpression::null();
        }

        // Postgres compares and returns one type per CASE, and the labels are text.
        $sql = $isPostgres ? "({$source->sql})::text" : $source->sql;
        $pairs = $isPostgres
            ? array_map(fn (array $label): array => [(string) $label[0], $label[1]], $labels)
            : $labels;

        return new CompiledExpression(
            "CASE {$sql}" . str_repeat(' WHEN ? THEN ?', count($pairs)) . ($keepsUnknown ? " ELSE {$sql}" : '') . ' END',
            [...$source->bindings, ...array_merge(...$pairs), ...($keepsUnknown ? $source->bindings : [])],
        );
    }
}
