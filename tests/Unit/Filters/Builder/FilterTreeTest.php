<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Filters\Builder\FilterTree;

function outlineTreeField(string $field, string $operator = 'equals', mixed $value = 'x'): array
{
    return ['type' => 'field_expression', 'data' => ['field' => $field, 'operator' => $operator, 'value' => $value], 'id' => $field];
}

function outlineTreeGroup(string $logic, array $expressions): array
{
    return ['type' => 'filter_group', 'data' => ['logic_operator' => $logic, 'expressions' => $expressions]];
}

describe('reading stored filters', function (): void {
    it('shows a single group\'s conditions as top-level items using that group\'s logic', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('or', [outlineTreeField('a'), outlineTreeField('b')])], 'and');

        expect($tree->isGrouped())->toBeFalse()
            ->and($tree->topLogic())->toBe('or')
            ->and(array_column($tree->topItems(), 'path'))->toBe(['g0.e0', 'g0.e1']);
    });

    it('shows each group as an item when there are several, using the global logic', function (): void {
        $tree = FilterTree::from([
            outlineTreeGroup('and', [outlineTreeField('a')]),
            outlineTreeGroup('or', [outlineTreeField('b'), outlineTreeField('c')]),
            outlineTreeGroup('and', []),
        ], 'and');

        expect($tree->isGrouped())->toBeTrue()
            ->and($tree->topLogic())->toBe('and')
            ->and($tree->topItems())->toBe([
                ['kind' => 'expression', 'path' => 'g0.e0'],
                ['kind' => 'set', 'path' => 'g1', 'members' => ['g1.e0', 'g1.e1']],
                ['kind' => 'set', 'path' => 'g2', 'members' => []],
            ]);
    });

    it('defaults a missing group logic to and and a missing global logic to or, like the query engine', function (): void {
        $tree = FilterTree::from([['data' => ['expressions' => [outlineTreeField('a')]]], outlineTreeGroup('and', [outlineTreeField('b')])], null);

        expect($tree->groupLogic(0))->toBe('and')
            ->and($tree->globalLogic)->toBe('or');
    });

    it('accepts enum and boolean logic values', function (): void {
        expect(FilterTree::normalizeLogic(LogicOperator::OR))->toBe('or')
            ->and(FilterTree::normalizeLogic(true))->toBe('and')
            ->and(FilterTree::normalizeLogic(false))->toBe('or')
            ->and(FilterTree::normalizeLogic('AND'))->toBe('and');
    });

    it('maps paths to state paths', function (): void {
        expect(FilterTree::statePathFor('g2'))->toBe('2')
            ->and(FilterTree::statePathFor('g2.e1'))->toBe('2.data.expressions.1')
            ->and(FilterTree::statePathFor('g2.e1.f0'))->toBe('2.data.expressions.1.data.fields.0')
            ->and(FilterTree::statePathFor('nope'))->toBeNull();
    });

    it('counts conditions inside related records', function (): void {
        $related = ['type' => 'relationship_expression', 'data' => ['relationship' => 'orders', 'fields' => [outlineTreeField('status'), outlineTreeField('total')]]];

        expect(FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a'), $related])], 'or')->totalConditions())->toBe(4);
    });
});

describe('editing', function (): void {
    it('adds the first condition in a new and group', function (): void {
        $tree = FilterTree::from([], 'or');
        $path = $tree->addTopLevel(outlineTreeField('a'));

        expect($path)->toBe('g0.e0')
            ->and($tree->groups[0]['data']['logic_operator'])->toBe('and');
    });

    it('adds to the single group, or as a new group when grouped', function (): void {
        $single = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')])], 'or');
        expect($single->addTopLevel(outlineTreeField('b')))->toBe('g0.e1');

        $grouped = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')]), outlineTreeGroup('and', [outlineTreeField('b')])], 'and');
        expect($grouped->addTopLevel(outlineTreeField('c')))->toBe('g2.e0')
            ->and($grouped->groups[2]['data']['expressions'][0]['id'])->toBe('c');
    });

    it('turns a lone condition into an "or" without restructuring', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')])], 'or');

        expect($tree->prepareAlternative('g0.e0'))->toBe(0)
            ->and($tree->groupLogic(0))->toBe('or')
            ->and($tree->groups)->toHaveCount(1);
    });

    it('splits a multi-condition group into one group per condition before adding an alternative, keeping results', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a'), outlineTreeField('b')])], 'or');

        $groupIndex = $tree->prepareAlternative('g0.e1');

        expect($groupIndex)->toBe(1)
            ->and($tree->globalLogic)->toBe('and')
            ->and($tree->groups)->toHaveCount(2)
            ->and($tree->groupLogic(0))->toBe('and')
            ->and($tree->groupLogic(1))->toBe('or');
    });

    it('adds an empty "any of" set, splitting the single group first', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('or', [outlineTreeField('a'), outlineTreeField('b')])], 'and');

        $index = $tree->addSet();

        expect($index)->toBe(2)
            ->and($tree->globalLogic)->toBe('or')
            ->and($tree->groups)->toHaveCount(3)
            ->and($tree->groupLogic(2))->toBe('or')
            ->and($tree->expressions(2))->toBe([]);

        $tree->pruneEmptyGroup(2);
        expect($tree->groups)->toHaveCount(2);
    });

    it('removes a set member and lets a one-member set show as a plain condition', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')]), outlineTreeGroup('or', [outlineTreeField('b'), outlineTreeField('c')])], 'and');

        expect($tree->remove('g1.e0'))->toBe('g1.e0')
            ->and($tree->topItems()[1])->toBe(['kind' => 'expression', 'path' => 'g1.e0']);
    });

    it('drops a group when its last condition is removed', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')]), outlineTreeGroup('and', [outlineTreeField('b')])], 'and');

        $next = $tree->remove('g0.e0');

        expect($tree->groups)->toHaveCount(1)
            ->and($next)->toBe('g0.e0');
    });

    it('removes a condition on related records and selects its parent', function (): void {
        $related = ['type' => 'relationship_expression', 'data' => ['relationship' => 'orders', 'fields' => [outlineTreeField('status'), outlineTreeField('total')]]];
        $tree = FilterTree::from([outlineTreeGroup('and', [$related])], 'or');

        expect($tree->remove('g0.e0.f0'))->toBe('g0.e0')
            ->and($tree->get('g0.e0')['data']['fields'])->toHaveCount(1)
            ->and($tree->get('g0.e0.f0')['data']['field'])->toBe('total');
    });

    it('duplicates a plain grouped condition into its own group', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')]), outlineTreeGroup('and', [outlineTreeField('b')])], 'and');

        $copy = $tree->duplicate('g0.e0');

        expect($copy)->toBe('g1.e0')
            ->and($tree->groups)->toHaveCount(3)
            ->and($tree->get('g1.e0')['data']['field'])->toBe('a')
            ->and($tree->get('g1.e0')['id'])->not->toBe('a');
    });

    it('duplicates within the single group', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a'), outlineTreeField('b')])], 'or');

        expect($tree->duplicate('g0.e0'))->toBe('g0.e1')
            ->and(array_column(array_column($tree->expressions(0), 'data'), 'field'))->toBe(['a', 'a', 'b']);
    });

    it('ungroups a set into top-level items', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')]), outlineTreeGroup('or', [outlineTreeField('b'), outlineTreeField('c')])], 'and');

        expect($tree->ungroup(1))->toBe('g1.e0')
            ->and($tree->groups)->toHaveCount(3)
            ->and(array_column($tree->topItems(), 'kind'))->toBe(['expression', 'expression', 'expression']);
    });

    it('switches the top-level logic on the group when there is one, on the global otherwise', function (): void {
        $single = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a'), outlineTreeField('b')])], 'or');
        $single->setTopLogic('or');
        expect($single->groupLogic(0))->toBe('or')->and($single->globalLogic)->toBe('or');

        $grouped = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')]), outlineTreeGroup('and', [outlineTreeField('b')])], 'or');
        $grouped->setTopLogic('and');
        expect($grouped->globalLogic)->toBe('and');
    });

    it('ignores paths that do not exist', function (): void {
        $tree = FilterTree::from([outlineTreeGroup('and', [outlineTreeField('a')])], 'or');

        expect($tree->remove('g5.e0'))->toBeNull()
            ->and($tree->duplicate('g0.e9'))->toBeNull()
            ->and($tree->replace('g1', []))->toBeFalse()
            ->and($tree->addToRelated('g0.e0', outlineTreeField('b')))->toBeNull();
    });
});
