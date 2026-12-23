<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use BackedEnum;
use Illuminate\Support\Str;

/**
 * Maps the stored filter-group list onto the outline the builder shows, and
 * applies the outline's edits back onto that list.
 *
 * The stored shape is never changed: it stays a list of `filter_group`s, each
 * holding `field_expression`, `relationship_expression` or
 * `aggregate_expression`s, combined by `settings.filters.global_logic_operator`.
 *
 * Two views of the same data:
 *
 * - One group (or none): the group's expressions are the top-level items and
 *   the group's own logic operator is the top-level "all / any" switch.
 * - Two or more groups: each group is a top-level item. A group with one
 *   expression shows as a plain condition; a group with more shows as an
 *   "any of / all of" set. The global logic operator is the top-level switch.
 *
 * Items are addressed by path: `g{i}` (group), `g{i}.e{j}` (expression) and
 * `g{i}.e{j}.f{k}` (condition inside a related-records expression).
 */
final class FilterTree
{
    public const string AND = 'and';

    public const string OR = 'or';

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    public function __construct(
        public array $groups,
        public string $globalLogic = self::OR,
    ) {
        $this->groups = array_values($groups);
    }

    /**
     * @param  array<int|string, mixed>|null  $groups
     */
    public static function from(?array $groups, mixed $globalLogic): self
    {
        $normalized = [];
        $seenIds = [];

        foreach ($groups ?? [] as $group) {
            if (! is_array($group)) {
                continue;
            }

            $group['type'] ??= 'filter_group';
            $group['data'] = is_array($group['data'] ?? null) ? $group['data'] : [];
            $group['data']['expressions'] = array_values(array_filter(
                is_array($group['data']['expressions'] ?? null) ? $group['data']['expressions'] : [],
                is_array(...),
            ));

            foreach ($group['data']['expressions'] as $index => $expression) {
                if (($expression['type'] ?? null) === 'relationship_expression') {
                    $fields = $expression['data']['fields'] ?? [];
                    $group['data']['expressions'][$index]['data']['fields'] = is_array($fields)
                        ? array_values(array_filter($fields, is_array(...)))
                        : [];
                }
            }

            // Every group carries a unique id; the builder keys its form state
            // by it, the same way the classic repeater keys its items.
            if (! is_string($group['id'] ?? null) || $group['id'] === '' || isset($seenIds[$group['id']])) {
                $group['id'] = (string) Str::uuid();
            }

            $seenIds[$group['id']] = true;
            $normalized[] = $group;
        }

        return new self($normalized, self::normalizeLogic($globalLogic, self::OR));
    }

    /**
     * The groups keyed by id, as the builder keeps them in form state.
     *
     * @return array<string, array<string, mixed>>
     */
    public function keyed(): array
    {
        $keyed = [];

        foreach ($this->groups as $group) {
            $id = is_string($group['id'] ?? null) && $group['id'] !== '' && ! isset($keyed[$group['id']])
                ? $group['id']
                : (string) Str::uuid();

            $group['id'] = $id;
            $keyed[$id] = $group;
        }

        return $keyed;
    }

    /**
     * Converts an outline path into the state path below the `filters` field
     * when groups are keyed by id.
     */
    public function keyedStatePathFor(string $path): ?string
    {
        $statePath = self::statePathFor($path);
        $parsed = self::parsePath($path);

        if ($statePath === null || $parsed === null || ! isset($this->groups[$parsed['group']]['id'])) {
            return null;
        }

        return preg_replace('/^\d+/', (string) $this->groups[$parsed['group']]['id'], $statePath);
    }

    public static function normalizeLogic(mixed $value, string $default = self::AND): string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if (is_bool($value)) {
            return $value ? self::AND : self::OR;
        }

        if (! is_string($value) || $value === '') {
            return $default;
        }

        return strtolower($value) === self::OR ? self::OR : self::AND;
    }

    public function isGrouped(): bool
    {
        return count($this->groups) > 1;
    }

    public function topLogic(): string
    {
        if ($this->isGrouped()) {
            return $this->globalLogic;
        }

        return self::normalizeLogic($this->groups[0]['data']['logic_operator'] ?? null);
    }

    public function groupLogic(int $groupIndex): string
    {
        return self::normalizeLogic($this->groups[$groupIndex]['data']['logic_operator'] ?? null);
    }

    /**
     * The outline's top-level items.
     *
     * @return array<int, array{kind: string, path: string, members?: array<int, string>}>
     */
    public function topItems(): array
    {
        if (! $this->isGrouped()) {
            $items = [];

            foreach (array_keys($this->expressions(0)) as $j) {
                $items[] = ['kind' => 'expression', 'path' => "g0.e{$j}"];
            }

            return $items;
        }

        $items = [];

        foreach ($this->groups as $i => $group) {
            $expressions = $this->expressions($i);

            if (count($expressions) === 1) {
                $items[] = ['kind' => 'expression', 'path' => "g{$i}.e0"];

                continue;
            }

            $items[] = [
                'kind' => 'set',
                'path' => "g{$i}",
                'members' => array_map(fn (int $j): string => "g{$i}.e{$j}", array_keys($expressions)),
            ];
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function expressions(int $groupIndex): array
    {
        return $this->groups[$groupIndex]['data']['expressions'] ?? [];
    }

    public function totalConditions(): int
    {
        $total = 0;

        foreach (array_keys($this->groups) as $i) {
            foreach ($this->expressions($i) as $expression) {
                $total++;

                if (($expression['type'] ?? null) === 'relationship_expression') {
                    $total += count($expression['data']['fields'] ?? []);
                }
            }
        }

        return $total;
    }

    /**
     * @return array{group: int, expression: ?int, field: ?int}|null
     */
    public static function parsePath(?string $path): ?array
    {
        if ($path === null || ! preg_match('/^g(\d+)(?:\.e(\d+)(?:\.f(\d+))?)?$/', $path, $matches)) {
            return null;
        }

        return [
            'group' => (int) $matches[1],
            'expression' => isset($matches[2]) ? (int) $matches[2] : null,
            'field' => isset($matches[3]) ? (int) $matches[3] : null,
        ];
    }

    /**
     * Converts an outline path into the state path below the `filters` field.
     */
    public static function statePathFor(string $path): ?string
    {
        $parsed = self::parsePath($path);

        if ($parsed === null) {
            return null;
        }

        $statePath = (string) $parsed['group'];

        if ($parsed['expression'] !== null) {
            $statePath .= ".data.expressions.{$parsed['expression']}";
        }

        if ($parsed['field'] !== null) {
            $statePath .= ".data.fields.{$parsed['field']}";
        }

        return $statePath;
    }

    public function exists(?string $path): bool
    {
        return $this->get($path) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(?string $path): ?array
    {
        $parsed = self::parsePath($path);

        if ($parsed === null) {
            return null;
        }

        $node = $this->groups[$parsed['group']] ?? null;

        if ($node === null || $parsed['expression'] === null) {
            return $node;
        }

        $node = $this->expressions($parsed['group'])[$parsed['expression']] ?? null;

        if ($node === null || $parsed['field'] === null) {
            return $node;
        }

        return $node['data']['fields'][$parsed['field']] ?? null;
    }

    public function parentPath(string $path): ?string
    {
        $parsed = self::parsePath($path);

        if ($parsed === null || $parsed['expression'] === null) {
            return null;
        }

        if ($parsed['field'] !== null) {
            return "g{$parsed['group']}.e{$parsed['expression']}";
        }

        return "g{$parsed['group']}";
    }

    /**
     * Whether the expression at this path is a member of a multi-condition set.
     */
    public function isSetMember(string $path): bool
    {
        $parsed = self::parsePath($path);

        return $parsed !== null
            && $parsed['expression'] !== null
            && $parsed['field'] === null
            && $this->isGrouped()
            && count($this->expressions($parsed['group'])) > 1;
    }

    // ------------------------------------------------------------------
    // Edits. Each returns the path of the item the editor should select.
    // ------------------------------------------------------------------

    /**
     * Adds an expression to the top level and returns its path.
     *
     * @param  array<string, mixed>  $expression
     */
    public function addTopLevel(array $expression): string
    {
        if ($this->groups === []) {
            $this->groups[] = self::makeGroup(self::AND, [$expression]);

            return 'g0.e0';
        }

        if (! $this->isGrouped()) {
            $this->groups[0]['data']['expressions'][] = $expression;

            return 'g0.e' . (count($this->expressions(0)) - 1);
        }

        $this->groups[] = self::makeGroup(self::AND, [$expression]);

        return 'g' . (count($this->groups) - 1) . '.e0';
    }

    /**
     * @param  array<string, mixed>  $expression
     */
    public function addToGroup(int $groupIndex, array $expression): ?string
    {
        if (! isset($this->groups[$groupIndex])) {
            return null;
        }

        $this->groups[$groupIndex]['data']['expressions'][] = $expression;

        return "g{$groupIndex}.e" . (count($this->expressions($groupIndex)) - 1);
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    public function addToRelated(string $relatedPath, array $condition): ?string
    {
        $parsed = self::parsePath($relatedPath);

        if ($parsed === null || $parsed['expression'] === null || $parsed['field'] !== null) {
            return null;
        }

        $expression = $this->get($relatedPath);

        if (($expression['type'] ?? null) !== 'relationship_expression') {
            return null;
        }

        $fields = $expression['data']['fields'] ?? [];
        $fields[] = $condition;
        $this->groups[$parsed['group']]['data']['expressions'][$parsed['expression']]['data']['fields'] = array_values($fields);

        return $relatedPath . '.f' . (count($fields) - 1);
    }

    /**
     * Replaces the node at a path, keeping its position.
     *
     * @param  array<string, mixed>  $node
     */
    public function replace(string $path, array $node): bool
    {
        $parsed = self::parsePath($path);

        if ($parsed === null || ! $this->exists($path)) {
            return false;
        }

        if ($parsed['expression'] === null) {
            $this->groups[$parsed['group']] = $node;
        } elseif ($parsed['field'] === null) {
            $this->groups[$parsed['group']]['data']['expressions'][$parsed['expression']] = $node;
        } else {
            $this->groups[$parsed['group']]['data']['expressions'][$parsed['expression']]['data']['fields'][$parsed['field']] = $node;
        }

        return true;
    }

    /**
     * Prepares an "or" alternative for the expression at this path and
     * returns the group the alternative should be added to.
     *
     * Results never change here: the expression alone is still the only
     * condition in its group until the alternative is added.
     */
    public function prepareAlternative(string $expressionPath): ?int
    {
        $parsed = self::parsePath($expressionPath);

        if ($parsed === null || $parsed['expression'] === null || $parsed['field'] !== null) {
            return null;
        }

        $groupIndex = $parsed['group'];
        $count = count($this->expressions($groupIndex));

        if ($this->isGrouped()) {
            if ($count === 1) {
                $this->groups[$groupIndex]['data']['logic_operator'] = self::OR;
            }

            return $groupIndex;
        }

        if ($count <= 1) {
            $this->groups[0]['data']['logic_operator'] = self::OR;

            return 0;
        }

        $this->splitSingleGroup();
        $this->groups[$parsed['expression']]['data']['logic_operator'] = self::OR;

        return $parsed['expression'];
    }

    /**
     * Adds an empty "any of" set and returns its group index.
     */
    public function addSet(): int
    {
        if ($this->groups === []) {
            $this->groups[] = self::makeGroup(self::OR, []);

            return 0;
        }

        if (! $this->isGrouped()) {
            $expressionCount = count($this->expressions(0));

            if ($expressionCount === 0) {
                $this->groups[0]['data']['logic_operator'] = self::OR;

                return 0;
            }

            $this->splitSingleGroup();
        }

        $this->groups[] = self::makeGroup(self::OR, []);

        return count($this->groups) - 1;
    }

    /**
     * Turns the single group into one group per expression. Results are
     * unchanged: the old group's logic becomes the global logic.
     */
    private function splitSingleGroup(): void
    {
        $group = $this->groups[0] ?? null;

        if ($group === null) {
            return;
        }

        $this->globalLogic = self::normalizeLogic($group['data']['logic_operator'] ?? null);

        $this->groups = array_map(
            fn (array $expression): array => self::makeGroup(self::AND, [$expression]),
            $this->expressions(0),
        );
    }

    /**
     * Removes the node at a path and returns the path to select next.
     */
    public function remove(string $path): ?string
    {
        $parsed = self::parsePath($path);

        if ($parsed === null || ! $this->exists($path)) {
            return null;
        }

        $groupIndex = $parsed['group'];

        if ($parsed['field'] !== null) {
            $fields = $this->get($this->parentPath($path))['data']['fields'] ?? [];
            unset($fields[$parsed['field']]);
            $this->groups[$groupIndex]['data']['expressions'][$parsed['expression']]['data']['fields'] = array_values($fields);

            return $this->parentPath($path);
        }

        if ($parsed['expression'] === null) {
            unset($this->groups[$groupIndex]);
            $this->groups = array_values($this->groups);

            return $this->firstTopLevelPath($groupIndex);
        }

        $expressions = $this->expressions($groupIndex);
        unset($expressions[$parsed['expression']]);
        $expressions = array_values($expressions);
        $this->groups[$groupIndex]['data']['expressions'] = $expressions;

        if ($expressions === []) {
            unset($this->groups[$groupIndex]);
            $this->groups = array_values($this->groups);

            return $this->firstTopLevelPath($groupIndex);
        }

        if (! $this->isGrouped()) {
            $next = min($parsed['expression'], count($expressions) - 1);

            return "g0.e{$next}";
        }

        if (count($expressions) === 1) {
            return "g{$groupIndex}.e0";
        }

        return "g{$groupIndex}";
    }

    private function firstTopLevelPath(int $near): ?string
    {
        $items = $this->topItems();

        if ($items === []) {
            return null;
        }

        if (! $this->isGrouped()) {
            return $items[min($near, count($items) - 1)]['path'];
        }

        return $items[min($near, count($items) - 1)]['path'];
    }

    /**
     * Copies the node at a path next to it and returns the copy's path.
     */
    public function duplicate(string $path): ?string
    {
        $parsed = self::parsePath($path);
        $node = $this->get($path);

        if ($parsed === null || $node === null) {
            return null;
        }

        $copy = self::withFreshIds($node);
        $groupIndex = $parsed['group'];

        if ($parsed['field'] !== null) {
            $fields = $this->get($this->parentPath($path))['data']['fields'] ?? [];
            array_splice($fields, $parsed['field'] + 1, 0, [$copy]);
            $this->groups[$groupIndex]['data']['expressions'][$parsed['expression']]['data']['fields'] = array_values($fields);

            return $this->parentPath($path) . '.f' . ($parsed['field'] + 1);
        }

        $isPlainTopLevelInGroupedView = $parsed['expression'] !== null
            && $this->isGrouped()
            && count($this->expressions($groupIndex)) === 1;

        if ($parsed['expression'] === null || $isPlainTopLevelInGroupedView) {
            $groupCopy = $parsed['expression'] === null
                ? $copy
                : self::makeGroup(self::AND, [$copy]);

            array_splice($this->groups, $groupIndex + 1, 0, [$groupCopy]);

            return $parsed['expression'] === null
                ? 'g' . ($groupIndex + 1)
                : 'g' . ($groupIndex + 1) . '.e0';
        }

        $expressions = $this->expressions($groupIndex);
        array_splice($expressions, $parsed['expression'] + 1, 0, [$copy]);
        $this->groups[$groupIndex]['data']['expressions'] = array_values($expressions);

        return "g{$groupIndex}.e" . ($parsed['expression'] + 1);
    }

    public function setTopLogic(string $logic): void
    {
        $logic = self::normalizeLogic($logic);

        if ($this->isGrouped()) {
            $this->globalLogic = $logic;

            return;
        }

        if (isset($this->groups[0])) {
            $this->groups[0]['data']['logic_operator'] = $logic;
        }
    }

    public function setGroupLogic(int $groupIndex, string $logic): void
    {
        if (isset($this->groups[$groupIndex])) {
            $this->groups[$groupIndex]['data']['logic_operator'] = self::normalizeLogic($logic);
        }
    }

    /**
     * Splits a set into one top-level item per member and returns the path
     * of the first one.
     */
    public function ungroup(int $groupIndex): ?string
    {
        if (! $this->isGrouped() || ! isset($this->groups[$groupIndex])) {
            return null;
        }

        $replacement = array_map(
            fn (array $expression): array => self::makeGroup(self::AND, [$expression]),
            $this->expressions($groupIndex),
        );

        if ($replacement === []) {
            return $this->remove("g{$groupIndex}");
        }

        array_splice($this->groups, $groupIndex, 1, $replacement);

        return "g{$groupIndex}.e0";
    }

    /**
     * Drops groups that have no expressions. Used when a new, still-empty
     * set is abandoned.
     */
    public function pruneEmptyGroup(int $groupIndex): void
    {
        if (isset($this->groups[$groupIndex]) && $this->expressions($groupIndex) === []) {
            unset($this->groups[$groupIndex]);
            $this->groups = array_values($this->groups);
        }
    }

    /**
     * Collapses a group that was turned into an "or" set for an alternative
     * that was then abandoned, so nothing changes.
     */
    public function restoreLogic(int $groupIndex, string $logic): void
    {
        $this->setGroupLogic($groupIndex, $logic);
    }

    /**
     * @param  array<int, array<string, mixed>>  $expressions
     * @return array<string, mixed>
     */
    public static function makeGroup(string $logic, array $expressions): array
    {
        return [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => $logic,
                'expressions' => array_values($expressions),
            ],
            'id' => (string) Str::uuid(),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public static function withFreshIds(array $node): array
    {
        if (array_key_exists('id', $node)) {
            $node['id'] = (string) Str::uuid();
        }

        foreach (['expressions', 'fields'] as $childKey) {
            if (isset($node['data'][$childKey]) && is_array($node['data'][$childKey])) {
                $node['data'][$childKey] = array_map(
                    fn ($child): mixed => is_array($child) ? self::withFreshIds($child) : $child,
                    $node['data'][$childKey],
                );
            }
        }

        return $node;
    }
}
