<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Filters\Builder\FilterOutlineField;
use Padmission\DataLens\Filters\Builder\FilterTree;
use Padmission\DataLens\Filters\Table\TableFilterBuilder;
use Padmission\DataLens\Filters\TableRepeater\DataTransformer;
use Padmission\DataLens\Filters\TableRepeater\FilterGroupRepeater;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Tests\Fixtures\Livewire\HostFilterForm;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as HostCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Support\OutlineBuilderHarness as Builder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

function outlineField(string $field, string $operator, mixed $value = null, array $extra = []): array
{
    return ['type' => 'field_expression', 'data' => array_merge(['field' => $field, 'operator' => $operator, 'value' => $value, 'value_start' => null, 'value_end' => null], $extra)];
}

function outlineGroup(?string $logic, array $expressions): array
{
    $data = ['expressions' => $expressions];

    if ($logic !== null) {
        $data['logic_operator'] = $logic;
    }

    return ['type' => 'filter_group', 'data' => $data];
}

function outlineRelated(string $relationship, string $type, array $fields = []): array
{
    return ['type' => 'relationship_expression', 'data' => [
        'parent_relationship' => $relationship,
        'relationship' => $relationship,
        'condition_type' => $type,
        'fields' => $fields,
    ]];
}

/**
 * Saves the way the edit slide-over's action does: the dehydrated filters
 * are written to the record.
 */
function outlineSave(Testable $component, CustomReport $report): CustomReport
{
    $field = Builder::field($component);
    $settings = $report->settings?->toArray() ?? [];
    $settings['filters']['global_logic_operator'] = FilterTree::normalizeLogic(
        $component->get('mountedActions.0.data.settings.filters.global_logic_operator'),
        'or',
    );

    $report->update([
        'filters' => $field->prepareForStorage($field->getState()),
        'settings' => $settings,
    ]);

    return $report->fresh();
}

describe('stored reports', function (): void {
    it('shows every condition as a sentence', function (): void {
        $report = Builder::report([
            outlineGroup('and', [outlineField('title', 'contains', 'Oak')]),
            outlineGroup('or', [
                outlineField('published_at', 'in_the_last', 30, ['date_unit' => 'days']),
                outlineField('user_id', 'between', null, ['value_start' => 1, 'value_end' => 9]),
            ]),
            outlineGroup('and', [outlineRelated('user', 'has', [outlineField('name', 'starts_with', 'A')])]),
        ], 'and');

        $text = Builder::text(Builder::open($report));

        expect($text)
            ->toContain('Show records matching all any of:')
            ->toContain('Title contains “Oak”')
            ->toContain('Any of these')
            ->toContain('Published At is in the last 30 days')
            ->toContain('User Id is between 1 and 9')
            ->toContain('Has a user')
            ->toContain('where Name starts with “A”');
    });

    it('opens every condition and saves without changing what the report matches', function (array $filters, ?string $globalLogic): void {
        $report = Builder::report($filters, $globalLogic);
        $before = Builder::sql($report);
        $component = Builder::open($report);
        $field = Builder::field($component);
        $tree = $field->getTree();

        $paths = [];
        foreach ($tree->topItems() as $item) {
            $paths[] = $item['path'];
            array_push($paths, ...($item['members'] ?? []));
        }
        foreach ($tree->groups as $i => $group) {
            foreach ($tree->expressions($i) as $j => $expression) {
                foreach (array_keys($expression['data']['fields'] ?? []) as $k) {
                    $paths[] = "g{$i}.e{$j}.f{$k}";
                }
            }
        }

        foreach ($paths as $path) {
            Builder::call($component, 'select', ['path' => $path]);
            expect(Builder::html($component))->toContain('dlfb-editor');
        }

        expect(Builder::field($component)->getBlockingIssues())->toBe([]);

        $component->callMountedAction();
        expect(array_filter(array_keys($component->errors()->toArray()), fn (string $key): bool => str_contains($key, 'filters')))->toBe([]);

        expect(Builder::sql(outlineSave($component, $report)))->toBe($before);
    })->with([
        'one text condition' => [[outlineGroup('and', [outlineField('title', 'equals', 'Hello')])], 'or'],
        'one group of several' => [[outlineGroup('and', [
            outlineField('title', 'not_equals', 'Draft'),
            outlineField('user_id', 'between', null, ['value_start' => 2, 'value_end' => 5]),
            outlineField('published_at', 'in_the_last', 7, ['date_unit' => 'weeks']),
        ])], 'or'],
        'an or group' => [[outlineGroup('or', [outlineField('title', 'contains', 'a'), outlineField('content', 'is_empty')])], null],
        'groups combined with or' => [[
            outlineGroup('and', [outlineField('title', 'starts_with', 'A')]),
            outlineGroup('or', [outlineField('user_id', 'greater_than', 3), outlineField('published_at', 'is_null')]),
        ], 'or'],
        'groups combined with and' => [[
            outlineGroup('and', [outlineField('title', 'ends_with', 'z')]),
            outlineGroup('and', [outlineField('published_at', 'this_year')]),
        ], 'and'],
        'a group saved without a logic operator' => [[outlineGroup(null, [outlineField('title', 'equals', 'x'), outlineField('content', 'equals', 'y')])], null],
        'an empty group next to others' => [[outlineGroup('and', []), outlineGroup('and', [outlineField('title', 'equals', 'x')])], 'and'],
        'related records with a condition' => [[outlineGroup('and', [outlineRelated('user', 'has', [outlineField('name', 'contains', 'Smith')])])], 'or'],
        'related records that must not exist' => [[outlineGroup('and', [outlineRelated('user', 'doesnt_have')])], 'or'],
        'a related condition stored the old way' => [[outlineGroup('and', [[
            'type' => 'relationship_expression',
            'data' => ['type' => 'has', 'parent_relationship' => 'user', 'child_relationship' => null, 'fields' => [outlineField('email', 'contains', '@')]],
        ]])], 'or'],
        'a comparison with another field' => [[outlineGroup('and', [outlineField('published_at', 'before', null, ['value_source' => 'field', 'value_field' => 'created_at'])])], 'or'],
        'a comparison with a dynamic value' => [[outlineGroup('and', [outlineField('published_at', 'on_or_after', null, ['value_source' => 'dynamic', 'value_dynamic' => 'today'])])], 'or'],
        'a list of values' => [[outlineGroup('and', [outlineField('title', 'equals', 'a'), outlineField('user_id', 'not_equals', 4)])], 'or'],
    ]);

    it('saves a related condition stored only in value_array exactly as the classic builder does', function (): void {
        $filters = [outlineGroup('and', [outlineRelated('user', 'has', [[
            'type' => 'field_expression',
            'data' => ['field' => 'name', 'operator' => 'in', 'value' => null, 'value_array' => ['Ann'], 'value_start' => null, 'value_end' => null],
        ]])])];

        $report = Builder::report($filters, 'or');
        $classic = Builder::report(DataTransformer::transformForDatabase(DataTransformer::transformForLivewire(json_decode($report->getRawOriginal('filters'), true))), 'or');

        $component = Builder::open($report);

        expect(Builder::text($component))->toContain('Not applied yet');
        expect(Builder::sql(outlineSave($component, $report)))->toBe(Builder::sql($classic));
    });

    it('moves a legacy date value into value before the condition can be edited', function (): void {
        $report = Builder::report([outlineGroup('and', [outlineField('published_at', 'after', '2020-01-01', ['date_value' => '2024-06-01'])])], 'or');
        $before = Builder::sql($report);

        $component = Builder::open($report);
        Builder::call($component, 'select', ['path' => 'g0.e0']);

        expect($component->get(Builder::statePath($component, '0.data.expressions.0.data.value')))->toBe('2024-06-01');
        expect(Builder::sql(outlineSave($component, $report)))->toBe($before);
    });
});

describe('aggregate conditions', function (): void {
    it('shows, opens and saves an aggregate condition without changing results', function (): void {
        $report = Builder::report([outlineGroup('and', [[
            'type' => 'aggregate_expression',
            'data' => [
                'relationship' => 'posts',
                'aggregate_function' => 'COUNT',
                'field' => '*',
                'operator' => 'greater_than',
                'value' => '1',
                'value_start' => null,
                'value_end' => null,
                'aggregate_filters' => [],
                'aggregate_filters_logic_operator' => 'and',
                'settings' => [],
            ],
        ]])], 'or', User::class);

        $before = Builder::sql($report);
        $component = Builder::open($report);

        expect(Builder::text($component))->toContain('Posts');

        Builder::call($component, 'select', ['path' => 'g0.e0']);
        expect(Builder::html($component))->toContain('Aggregate condition');

        expect(Builder::field($component)->getBlockingIssues())->toBe([])
            ->and(Builder::sql(outlineSave($component, $report)))->toBe($before);
    });

    it('adds an aggregate condition on a to-many relationship', function (): void {
        $component = Builder::open(Builder::report([], 'or', User::class));

        Builder::call($component, 'pickAggregate');

        $expression = Builder::state($component)[0]['data']['expressions'][0];

        expect($expression['type'])->toBe('aggregate_expression')
            ->and($expression['data']['aggregate_function'])->toBe('COUNT')
            ->and($expression['data']['field'])->toBe('*')
            ->and(Builder::field($component)->getIssues())->toHaveCount(1);
    });

    it('does not offer aggregate conditions when aggregate filters are off', function (): void {
        config()->set('data-lens.features.aggregation.filters_enabled', false);
        $component = Builder::open(Builder::report([], 'or', User::class));

        Builder::call($component, 'pickAggregate');

        expect(Builder::state($component))->toBe([]);
    });
});

describe('building filters', function (): void {
    it('starts an empty report in the field picker', function (): void {
        $component = Builder::open(Builder::report([], 'or'));

        expect(Builder::text($component))->toContain('What do you want to filter by?');
    });

    it('adds a field condition and stores it in the classic shape', function (): void {
        $report = Builder::report([], 'or');
        $component = Builder::open($report);

        Builder::call($component, 'pickField', ['field' => 'title']);
        $component->set(Builder::statePath($component, '0.data.expressions.0.data.operator'), 'equals');
        $component->set(Builder::statePath($component, '0.data.expressions.0.data.text_value'), 'Launch');

        $saved = outlineSave($component, $report);
        $stored = json_decode($saved->getRawOriginal('filters'), true);

        expect($stored)->toHaveCount(1)
            ->and($stored[0]['type'])->toBe('filter_group')
            ->and($stored[0]['data']['logic_operator'])->toBe('and')
            ->and($stored[0]['data']['expressions'][0]['type'])->toBe('field_expression')
            ->and($stored[0]['data']['expressions'][0]['data'])->toMatchArray([
                'field' => 'title',
                'operator' => 'equals',
                'value' => 'Launch',
                'value_source' => 'literal',
            ])
            ->and($stored[0]['data']['expressions'][0]['data'])->not->toHaveKeys(['text_value', 'select_value', 'number_value']);

        expect(Post::query()->tap(fn (Illuminate\Database\Eloquent\Builder $query): Illuminate\Database\Eloquent\Builder => TableFilterBuilder::apply($query, $saved->filters, Post::class, null, $saved))->toRawSql())
            ->toContain("`title` = 'Launch'");
    });

    it('adds a related-records condition with its first condition selected', function (): void {
        $component = Builder::open(Builder::report([], 'or'));

        Builder::call($component, 'pickRelated', ['segments' => ['user'], 'conditionType' => 'doesnt_have', 'field' => 'email']);

        $state = Builder::state($component);
        expect($state[0]['data']['expressions'][0]['type'])->toBe('relationship_expression')
            ->and($state[0]['data']['expressions'][0]['data'])->toMatchArray([
                'parent_relationship' => 'user',
                'relationship' => 'user',
                'condition_type' => 'doesnt_have',
            ])
            ->and($state[0]['data']['expressions'][0]['data']['fields'][0]['data']['field'])->toBe('email')
            ->and(Builder::field($component)->getUi()['selected'])->toBe('g0.e0.f0');
    });

    it('turns two conditions into a top level and an "any of" set without changing results', function (): void {
        foreach ([['a', 'b'], ['a', 'x'], ['x', 'b'], ['x', 'x']] as [$title, $content]) {
            Post::query()->insert(['title' => $title, 'content' => $content, 'created_at' => now(), 'updated_at' => now()]);
        }

        $report = Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a'), outlineField('content', 'equals', 'b')])], 'or');
        $before = Builder::matchingIds($report);
        $component = Builder::open($report);

        Builder::call($component, 'addAlternative', ['path' => 'g0.e1']);
        $tree = Builder::field($component)->getTree();

        expect($tree->isGrouped())->toBeTrue()
            ->and($tree->globalLogic)->toBe('and')
            ->and($tree->groupLogic(1))->toBe('or')
            ->and($before)->toHaveCount(1)
            ->and(Builder::matchingIds(outlineSave($component, $report)))->toBe($before);
    });

    it('puts everything back when an alternative is never added', function (): void {
        $report = Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a')])], 'or');
        $component = Builder::open($report);

        Builder::call($component, 'addAlternative', ['path' => 'g0.e0']);
        expect(Builder::field($component)->getTree()->groupLogic(0))->toBe('or');

        Builder::call($component, 'cancelPicker');
        expect(Builder::field($component)->getTree()->groupLogic(0))->toBe('and');
    });

    it('removes a new empty set when the picker is cancelled', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a')])], 'or'));

        Builder::call($component, 'addSet');
        expect(Builder::field($component)->getTree()->groups)->toHaveCount(2);

        Builder::call($component, 'cancelPicker');
        expect(Builder::field($component)->getTree()->groups)->toHaveCount(1);
    });

    it('switches how conditions combine', function (): void {
        $component = Builder::open(Builder::report([
            outlineGroup('and', [outlineField('title', 'equals', 'a')]),
            outlineGroup('and', [outlineField('content', 'equals', 'b'), outlineField('user_id', 'equals', 1)]),
        ], 'and'));

        Builder::call($component, 'setTopLogic', ['logic' => 'or']);
        Builder::call($component, 'setGroupLogic', ['group' => 1, 'logic' => 'or']);

        expect($component->get('mountedActions.0.data.settings.filters.global_logic_operator'))->toBe('or')
            ->and(Builder::state($component)[1]['data']['logic_operator'])->toBe('or');
    });

    it('duplicates, removes and ungroups', function (): void {
        $component = Builder::open(Builder::report([
            outlineGroup('and', [outlineField('title', 'equals', 'a')]),
            outlineGroup('or', [outlineField('content', 'equals', 'b'), outlineField('user_id', 'equals', 1)]),
        ], 'and'));

        Builder::call($component, 'duplicate', ['path' => 'g0.e0']);
        expect(Builder::state($component))->toHaveCount(3);

        Builder::call($component, 'remove', ['path' => 'g1']);
        expect(Builder::state($component))->toHaveCount(2);

        Builder::call($component, 'ungroup', ['group' => 1]);
        expect(Builder::state($component))->toHaveCount(3);
    });

    it('changes a condition\'s field and keeps the value when the type matches', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'contains', 'Oak')])], 'or'));

        Builder::call($component, 'openPicker', ['kind' => 'replace', 'path' => 'g0.e0']);
        Builder::call($component, 'pickField', ['field' => 'content']);

        expect(Builder::state($component)[0]['data']['expressions'][0]['data'])->toMatchArray([
            'field' => 'content',
            'operator' => 'contains',
            'value' => 'Oak',
        ]);
    });

    it('ignores fields and relationships the report cannot use', function (): void {
        $component = Builder::open(Builder::report([], 'or'));

        Builder::call($component, 'pickField', ['field' => 'password; drop table users']);
        Builder::call($component, 'pickRelated', ['segments' => ['secrets'], 'conditionType' => 'has']);

        expect(Builder::state($component))->toBe([]);
    });

    it('offers fields on related records in search', function (): void {
        $component = Builder::open(Builder::report([], 'or'));
        $results = Builder::field($component)->searchRelated('email');

        expect(collect($results)->where('relationship', 'user')->pluck('label')->all())
            ->toContain('Email')
            ->toContain('Email Verified At');
    });

    it('counts the records the unsaved filters match', function (): void {
        Post::query()->insert([
            ['title' => 'Alpha', 'content' => 'x', 'created_at' => now(), 'updated_at' => now()],
            ['title' => 'Beta', 'content' => 'x', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'Alpha')])], 'or'));

        expect(Builder::field($component)->countMatchingRecords())->toMatchArray(['count' => 1, 'error' => null]);
    });

    it('does not count across tenants when tenant awareness is on and no tenant resolves', function (): void {
        Post::query()->insert([
            ['title' => 'Alpha', 'content' => 'x', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'Alpha')])], 'or'));
        config()->set('data-lens.tenant_aware', true);

        expect(Builder::field($component)->countMatchingRecords())->toMatchArray([
            'count' => null,
            'error' => __('data-lens::data-lens.filter_builder.count.no_tenant'),
        ]);

        config()->set('data-lens.tenant_context.allow_without_tenant', fn (): bool => true);

        expect(Builder::field($component)->countMatchingRecords())->toMatchArray(['count' => 1, 'error' => null]);
    });

    it('does not count a model that reports cannot use', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'Alpha')])], 'or'));
        $component->set('mountedActions.0.data.data_model', CustomReport::class);

        expect(Builder::field($component)->countMatchingRecords())->toMatchArray([
            'count' => null,
            'error' => __('data-lens::data-lens.filter_builder.count.unavailable'),
        ]);
    });

    it('does not count conditions on fields the picker does not offer', function (): void {
        config()->set('data-lens.excluded_columns.global', ['content']);
        CacheManager::clear();

        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('content', 'contains', 'x')])], 'or'));

        expect(Builder::field($component)->countMatchingRecords())->toMatchArray([
            'count' => null,
            'error' => __('data-lens::data-lens.filter_builder.count.unavailable'),
        ]);
    });

    it('works in a host app form that names its model', function (): void {
        Post::query()->insert([
            ['title' => 'Alpha', 'content' => 'x', 'created_at' => now(), 'updated_at' => now()],
            ['title' => 'Beta', 'content' => 'x', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $component = Livewire::test(HostFilterForm::class)
            ->assertSee(__('data-lens::data-lens.filter_builder.outline.add_condition'))
            ->set('data.filters', [outlineGroup('and', [outlineField('title', 'equals', 'Alpha')])]);

        $field = collect($component->instance()->form->getFlatComponents(withHidden: true))
            ->first(fn ($candidate): bool => $candidate instanceof FilterOutlineField);

        expect($field->getModelClass())->toBe(Post::class)
            ->and($field->countMatchingRecords())->toMatchArray(['count' => 1, 'error' => null]);
    });
});

describe('saving', function (): void {
    it('stops a new, incomplete condition from being saved', function (): void {
        $component = Builder::open(Builder::report([], 'or'));

        Builder::call($component, 'pickField', ['field' => 'title']);
        $component->callMountedAction();

        expect($component->errors()->has('mountedActions.0.data.filters'))->toBeTrue();
    });

    it('lets a report save when an older condition is incomplete and untouched', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', '')])], 'or'));

        expect(Builder::field($component)->getIssues())->toHaveCount(1)
            ->and(Builder::field($component)->getBlockingIssues())->toBe([]);

        Builder::call($component, 'select', ['path' => 'g0.e0']);
        $component->callMountedAction();

        expect(array_filter(array_keys($component->errors()->toArray()), fn (string $key): bool => str_contains($key, 'filters')))->toBe([]);
    });

    it('blocks an older incomplete condition once it is changed', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', '')])], 'or'));

        Builder::call($component, 'select', ['path' => 'g0.e0']);
        $component->set(Builder::statePath($component, '0.data.expressions.0.data.operator'), 'contains');

        expect(Builder::field($component)->getBlockingIssues())->toHaveCount(1);
    });
});

describe('rendering', function (): void {
    it('re-renders only the builder when it is clicked', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a'), outlineField('title', 'equals', 'b')])], 'or'));

        Builder::call($component, 'select', ['path' => 'g0.e1']);
        $effects = \Livewire\invade($component)->lastState->getEffects();

        expect(array_keys($effects['partials'] ?? []))->toBe(['schema-component::' . Builder::field($component)->getKey()])
            ->and($effects)->not->toHaveKey('html');
    });

    it('re-renders only the builder when an input in the editor changes', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a')])], 'or'));

        Builder::call($component, 'select', ['path' => 'g0.e0']);
        $component->set(Builder::statePath($component, '0.data.expressions.0.data.operator'), 'contains');
        $effects = \Livewire\invade($component)->lastState->getEffects();

        expect(array_keys($effects['partials'] ?? []))->toBe(['schema-component::' . Builder::field($component)->getKey()])
            ->and(Builder::text($component))->toContain('Title contains “a”');
    });

    it('renders nothing when it only counts matching records', function (): void {
        $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a')])], 'or'));

        Builder::call($component, 'countMatchingRecords');
        $effects = \Livewire\invade($component)->lastState->getEffects();

        expect($effects['partials'] ?? [])->toBe([])
            ->and($effects)->not->toHaveKey('html');
    });
});

it('treats a report saved without top-level logic as "any" from the moment it opens', function (): void {
    $report = Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a')])]);
    CustomReport::query()->whereKey($report->getKey())->toBase()->update(['settings' => null]);

    $component = Builder::open($report->fresh());

    expect($component->get('mountedActions.0.data.settings.filters.global_logic_operator'))->toBe('or');
});

it('keeps the classic builder when configured', function (): void {
    config()->set('data-lens.features.filter_builder.style', 'classic');

    $component = Builder::open(Builder::report([outlineGroup('and', [outlineField('title', 'equals', 'a')])], 'or'));
    $schema = $component->instance()->getSchema($component->instance()->getMountedActionSchemaName());
    $types = array_map(get_class(...), $schema->getFlatComponents(withHidden: true));

    expect($types)->toContain(FilterGroupRepeater::class)
        ->not->toContain(FilterOutlineField::class);
});

describe('value suggestions', function (): void {
    beforeEach(function (): void {
        app()->setBasePath(dirname(__DIR__, 3));
        Filament::setCurrentPanel(Filament::getPanel('test'));
        DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);
    });

    function suggestionsHtml(string $stateModel, string $field): string
    {
        $report = Builder::report([outlineGroup('and', [outlineField($field, 'equals', 'a')])], 'and');

        $component = Builder::open($report);
        $component->set('mountedActions.0.data', [...$component->get('mountedActions.0.data'), 'data_model' => $stateModel]);
        Builder::call($component, 'select', ['path' => 'g0.e0']);

        return Builder::html($component);
    }

    it('suggests values of an ordinary model', function (): void {
        Post::factory()->create(['title' => 'Alpha harbour']);

        expect(suggestionsHtml(Post::class, 'title'))->toContain('Alpha harbour');
    });

    it('never suggests values of a Data Lens model sent from the browser', function (): void {
        CustomReport::factory()->createSimple(['name' => 'Private payroll', 'creator_id' => auth()->id(), 'data_model' => Post::class]);

        expect(suggestionsHtml(HostCustomReport::class, 'name'))->not->toContain('Private payroll');
    });
});
