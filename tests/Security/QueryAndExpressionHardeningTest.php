<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Livewire;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportDefinitionValidator;
use Padmission\DataLens\Builder\SummaryDefinition;
use Padmission\DataLens\Columns\Table\Aggregate\StandardFieldProcessor;
use Padmission\DataLens\Columns\Table\CalculatedColumn;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnAliasData;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Filters\Builder\FilterIssues;
use Padmission\DataLens\Filters\Builder\FilterOutlineField;
use Padmission\DataLens\Filters\Table\FilterContext;
use Padmission\DataLens\Filters\Table\Strategies\Aggregate\AggregateExpressionBuilder;
use Padmission\DataLens\Filters\Table\Strategies\Aggregate\ConditionApplicator;
use Padmission\DataLens\Filters\Table\Strategies\Aggregate\DateConditionHandler;
use Padmission\DataLens\Filters\Table\Strategies\AggregateFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\RelationshipFilterStrategy;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource\Pages\CreateCustomReport;
use Padmission\DataLens\Services\AggregateQueryModifier;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\OrderItem;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

class SideEffectProbeClass
{
    public static int $constructed = 0;

    public static int $fromCalled = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    public static function from(array $payload): self
    {
        self::$fromCalled++;

        return new self;
    }
}

class ArrayCastNameUser extends User
{
    protected $table = 'users';

    protected function casts(): array
    {
        return [...parent::casts(), 'name' => 'array'];
    }
}

class ArrayCastUserOrder extends Order
{
    protected $table = 'orders';

    public function user(): BelongsTo
    {
        return $this->belongsTo(ArrayCastNameUser::class, 'user_id');
    }
}

class SchemaQualifiedOrder extends Order
{
    protected $table = 'sales.orders';
}

class SingleTargetPayable extends Payable
{
    protected $table = 'payables';

    public static function dataLensMorphTargets(): array
    {
        return ['payeeable' => [PayableTargetA::class]];
    }

    public function email(): BelongsTo
    {
        return $this->belongsTo(PayableTargetA::class, 'payeeable_id');
    }

    public function sibling(): BelongsTo
    {
        return $this->belongsTo(Payable::class, 'id');
    }
}

class ProbeOrderModel extends Order
{
    protected $table = 'orders';

    public static int $dangerousMethodCalls = 0;

    public function dangerousAction(): bool
    {
        self::$dangerousMethodCalls++;

        return true;
    }

    public function commentedAction()
    {
        self::$dangerousMethodCalls++;

        return null; // return $this->hasMany(Order::class);
    }

    public function chainedOrders()
    {
        return $this
            ->hasMany(Order::class, 'user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function purgeItems()
    {
        return $this->items()->delete();
    }

    public function purgeItemsThroughBuilder()
    {
        return $this->hasMany(OrderItem::class, 'order_id')->delete();
    }

    public function positiveItems()
    {
        return $this->hasMany(OrderItem::class, 'order_id')->where('quantity', '>', 0)->orderBy('id');
    }

    public function loopingRelationA()
    {
        return $this->loopingRelationB();
    }

    public function loopingRelationB()
    {
        return $this->loopingRelationA();
    }

    public function delegatedItems()
    {
        return $this->positiveItems();
    }

    public function localVariableItems()
    {
        self::$dangerousMethodCalls++;
        $relation = $this->hasMany(OrderItem::class, 'order_id');

        return $relation;
    }

    public function scopedItems()
    {
        self::$dangerousMethodCalls++;

        return $this->hasMany(OrderItem::class, 'order_id')->expensive();
    }

    public function conditionalItems()
    {
        self::$dangerousMethodCalls++;

        return $this->hasMany(OrderItem::class, 'order_id')->when(true, fn ($query) => $query->delete());
    }
}

class DynamicRelationUser extends User
{
    protected $table = 'users';
}

describe('Query & Expression Security Hardening', function () {
    beforeEach(function () {
        SafeIdentifierEscaper::reset();
        SideEffectProbeClass::$constructed = 0;
        SideEffectProbeClass::$fromCalled = 0;
        ProbeOrderModel::$dangerousMethodCalls = 0;
    });

    describe('CRIT-01: AggregateExpressionBuilder SQLi protection', function () {
        test('rejects injected SQL in aggregate_function', function () {
            $filter = AggregateFilterExpression::from([
                'type' => 'aggregate_expression',
                'data' => [
                    'relationship' => 'orders',
                    'aggregate_function' => 'COUNT(*) FROM users WHERE 1=1) UNION SELECT id FROM users --',
                    'field' => 'total',
                    'operator' => 'greater_than',
                    'value' => 0,
                ],
            ]);

            expect(fn () => (new AggregateExpressionBuilder)->build($filter, new Order, Order::class))
                ->toThrow(InvalidReportDefinition::class, 'A filter totals related records with an unsupported function');
        });

        test('rejects aggregate functions outside the allowlist with a reason', function () {
            $filter = AggregateFilterExpression::from([
                'type' => 'aggregate_expression',
                'data' => [
                    'relationship' => 'orders',
                    'aggregate_function' => 'stddev',
                    'field' => 'total',
                    'operator' => 'greater_than',
                    'value' => 0,
                ],
            ]);

            expect(fn () => (new AggregateFilterStrategy)->apply(User::query(), $filter, User::class))
                ->toThrow(InvalidReportDefinition::class, 'A filter totals related records with STDDEV, which isn\'t available for this report.');
        });

        test('allows standard SQL aggregate functions', function (string $fn, string $expectedPrefix) {
            $filter = AggregateFilterExpression::from([
                'type' => 'aggregate_expression',
                'data' => [
                    'relationship' => 'orders',
                    'aggregate_function' => $fn,
                    'field' => 'total',
                    'operator' => 'greater_than',
                    'value' => 0,
                ],
            ]);

            $expr = (new AggregateExpressionBuilder)->build($filter, new Order, Order::class);

            expect($expr)->toStartWith($expectedPrefix);
        })->with([
            ['count', 'COUNT('],
            ['sum', 'SUM('],
            ['avg', 'AVG('],
            ['min', 'MIN('],
            ['max', 'MAX('],
            ['count_distinct', 'COUNT(DISTINCT '],
        ]);

        test('the filter builder flags an aggregate condition whose function is outside the allowlist', function (string $function, bool $flagged) {
            $issue = FilterIssues::forExpression([
                'type' => 'aggregate_expression',
                'data' => [
                    'relationship' => 'orders',
                    'aggregate_function' => $function,
                    'field' => 'total',
                    'operator' => 'greater_than',
                    'value' => 0,
                ],
            ], User::class);

            expect($issue)->toBe($flagged ? __('data-lens::data-lens.filter_builder.issues.aggregate_incomplete') : null);
        })->with([
            'injected' => ['SUM/**/', true],
            'unsupported' => ['stddev', true],
            'allowed' => ['sum', false],
        ]);
    });

    describe('CRIT-02: DateConditionHandler & ConditionApplicator SQLi protection', function () {
        test('DateConditionHandler rejects malicious SQL in field identifier', function () {
            $query = Order::query();

            expect(fn () => (new DateConditionHandler)->apply($query, [
                'field' => 'orders.created_at) OR 1=1 --',
                'operator' => 'equals',
                'value' => '2026-01-01',
            ], 'where'))->toThrow(InvalidArgumentException::class);
        });

        test('ConditionApplicator strips malicious and cross-table nested filter fields', function () {
            $query = Order::query();
            $applicator = new ConditionApplicator;

            $applicator->applyNestedConditions($query, [
                [
                    'type' => 'filter_group',
                    'data' => [
                        'logic_operator' => 'and',
                        'conditions' => [
                            [
                                'type' => 'field_expression',
                                'data' => [
                                    'field' => 'orders.created_at) OR 1=1 --',
                                    'operator' => 'equals',
                                    'value' => '2026-01-01',
                                ],
                            ],
                            [
                                'type' => 'field_expression',
                                'data' => [
                                    'field' => 'users.password',
                                    'operator' => 'equals',
                                    'value' => 'secret',
                                ],
                            ],
                        ],
                    ],
                ],
            ], 'and', Order::class);

            $sql = $query->toSql();

            expect($sql)->not->toContain('OR 1=1')
                ->and($sql)->not->toContain('password');
        });
    });

    describe('HIGH-01: Arbitrary Eloquent method invocation protection', function () {
        test('does not invoke delete() or custom 0-arg methods on models via relationship traversal', function () {
            $order = Order::factory()->create(['total' => 100]);

            expect(ModelService::isRelationMethod(Order::class, 'delete'))->toBeFalse()
                ->and(ModelService::isRelationMethod(Order::class, 'save'))->toBeFalse()
                ->and(ModelService::isRelationMethod(ProbeOrderModel::class, 'dangerousAction'))->toBeFalse()
                ->and(ModelService::isRelationMethod(Order::class, 'user'))->toBeTrue();

            expect(ModelService::resolveRelation($order, 'delete', useProvidedInstance: true))->toBeNull()
                ->and(ModelService::resolveRelation(ProbeOrderModel::class, 'dangerousAction'))->toBeNull()
                ->and(ModelService::reachesDataLensModel($order, 'delete'))->toBeFalse();

            // Verify persisted row was NOT deleted and custom method was NOT called
            expect(Order::query()->whereKey($order->getKey())->exists())->toBeTrue()
                ->and(ProbeOrderModel::$dangerousMethodCalls)->toBe(0);
        });

        test('relation text inside a comment does not make an untyped method a relation', function () {
            expect(ModelService::isRelationMethod(ProbeOrderModel::class, 'commentedAction'))->toBeFalse()
                ->and(ModelService::resolveRelation(ProbeOrderModel::class, 'commentedAction'))->toBeNull()
                ->and(ProbeOrderModel::$dangerousMethodCalls)->toBe(0)
                ->and(ModelService::isRelationMethod(ProbeOrderModel::class, 'chainedOrders'))->toBeTrue();
        });

        test('a relation registered with resolveRelationUsing after a rejected lookup is recognized', function () {
            expect(ModelService::isRelationMethod(ProbeOrderModel::class, 'lateRegisteredBuyer'))->toBeFalse();

            ProbeOrderModel::resolveRelationUsing('lateRegisteredBuyer', fn (Order $order): BelongsTo => $order->belongsTo(User::class, 'user_id'));

            expect(ModelService::isRelationMethod(ProbeOrderModel::class, 'lateRegisteredBuyer'))->toBeTrue();
        });

        test('TableColumnConfigurator never invokes a non-relation method named as a column relationship', function () {
            $columnData = new ColumnData(
                field: 'total',
                label: 'Probe',
                type: ColumnType::TEXT,
                relationship: 'dangerousAction',
                classification: ColumnClassification::SIMPLE,
            );

            $column = TextColumn::make('probe')->table(Table::make(new MinimalTableProvider));
            app(TableColumnConfigurator::class)->configure(new ProbeOrderModel, $column, $columnData);
            $column->applySort(ProbeOrderModel::query(), 'asc');

            expect(ProbeOrderModel::$dangerousMethodCalls)->toBe(0);
        });

        test('StandardFieldProcessor COUNT_DISTINCT and CONCATENATE never invoke delete() on persisted records', function () {
            $order = Order::factory()->create(['total' => 100]);
            $processor = app(StandardFieldProcessor::class);

            foreach ([AggregateFunction::COUNT_DISTINCT, AggregateFunction::CONCATENATE] as $fn) {
                $columnData = new ColumnData(
                    field: 'id',
                    label: 'Malicious',
                    type: ColumnType::TEXT,
                    aggregateFunction: $fn,
                    relationship: 'delete',
                    classification: ColumnClassification::AGGREGATE,
                );

                $column = TextColumn::make('malicious')
                    ->table(Table::make(new MinimalTableProvider));
                $processor->configureStandardColumn($column, new Order, $columnData, collect([$columnData]));

                // Evaluate the column state closure directly against the live persisted $order
                $state = $column->record($order)->getState();

                expect($state)->toBeIn([0, '0', null]);
            }

            expect(Order::query()->whereKey($order->getKey())->exists())->toBeTrue();
        });
    });

    describe('HIGH-02: MorphTo arbitrary class instantiation & target allowlist', function () {
        test('rejects arbitrary PHP classes and undeclared models as MorphTo targets without instantiating them', function () {
            expect(MorphTargetResolver::isAllowedTarget(Payable::class, 'payeeable', SideEffectProbeClass::class))->toBeFalse()
                ->and(MorphTargetResolver::isAllowedTarget(Payable::class, 'payeeable', Order::class))->toBeFalse()
                ->and(MorphTargetResolver::isAllowedTarget(Payable::class, 'payeeable', CustomReport::class))->toBeFalse()
                ->and(MorphTargetResolver::isAllowedTarget(Payable::class, 'payeeable', PayableTargetA::class))->toBeTrue();

            // Neither compiler nor ModelService should instantiate SideEffectProbeClass
            $relCompiled = RelationColumnExpressionCompiler::compile(
                new Payable,
                'payeeable@' . SideEffectProbeClass::class,
                'name',
            );

            $modelClass = ModelService::getClassFromRelationship(
                Payable::class,
                'payeeable@' . SideEffectProbeClass::class,
            );

            expect($relCompiled)->toBeNull()
                ->and($modelClass)->toBeNull()
                ->and(SideEffectProbeClass::$constructed)->toBe(0);
        });

        test('rejects a declared MorphTo target that is excluded after its targets were cached', function (): void {
            config()->set('data-lens.cache.enabled', true);

            expect(MorphTargetResolver::isAllowedTarget(Payable::class, 'payeeable', PayableTargetA::class))->toBeTrue();

            config()->set('data-lens.excluded_models', [PayableTargetA::class]);

            expect(MorphTargetResolver::isAllowedTarget(Payable::class, 'payeeable', PayableTargetA::class))->toBeFalse();
        });

        test('RelationshipFilterStrategy fails closed on undeclared MorphTo target', function () {
            $filter = RelationshipExpression::from([
                'type' => 'relationship_expression',
                'data' => [
                    'relationship' => 'payeeable@' . Order::class,
                    'condition_type' => 'has',
                    'fields' => [],
                ],
            ]);

            $query = Payable::query();
            (new RelationshipFilterStrategy)->apply($query, $filter, Payable::class);

            expect($query->toSql())->toContain('1 = 0');
        });
    });

    describe('CRIT-05: Excluded column and model enforcement', function () {
        test('FallbackExpressionCompiler refuses excluded columns', function () {
            $definition = FallbackDefinition::from([
                'sources' => [
                    ['type' => 'column', 'field' => 'password'],
                    ['type' => 'literal', 'literal' => 'fallback'],
                ],
                'treat_blank_as_missing' => false,
            ]);

            $compiled = FallbackExpressionCompiler::compile($definition, new User, ColumnType::TEXT, 'mysql');

            expect($compiled->sql)->not->toContain('password')
                ->and($compiled->sql)->toBe('?');
        });

        test('CalculatedFieldQueryModifier refuses excluded column operands', function () {
            $report = CustomReport::factory()->create([
                'data_model' => User::class,
                'columns' => [
                    [
                        'field' => 'leaked_pw',
                        'label' => 'Leaked',
                        'type' => ColumnType::NUMBER->value,
                        'classification' => ColumnClassification::CALCULATED->value,
                        'calculatedExpression' => [
                            'leftOperand' => 'password',
                            'operation' => CalculatedFieldOperation::ADD->value,
                            'rightOperand' => '0',
                            'leftOperandType' => 'column',
                            'rightOperandType' => 'constant',
                        ],
                    ],
                ],
            ]);

            $query = User::query();
            (new CalculatedFieldQueryModifier)->apply($query, $report);

            expect($query->toSql())->not->toContain('password')
                ->and($query->toSql())->toContain('NULL as calculated_leaked_pw');
        });

        test('CalculatedFieldQueryModifier refuses an aggregate operand over an excluded related column', function () {
            config()->set('data-lens.excluded_columns.models', [Order::class => ['total']]);

            $report = CustomReport::factory()->create([
                'data_model' => User::class,
                'columns' => [
                    [
                        'field' => 'total',
                        'relationship' => 'orders',
                        'label' => 'Order Total',
                        'type' => ColumnType::NUMBER->value,
                        'classification' => ColumnClassification::AGGREGATE->value,
                        'aggregateFunction' => AggregateFunction::SUM->value,
                    ],
                    [
                        'field' => 'leaked_total',
                        'label' => 'Leaked',
                        'type' => ColumnType::NUMBER->value,
                        'classification' => ColumnClassification::CALCULATED->value,
                        'calculatedExpression' => [
                            'leftOperand' => 'total',
                            'operation' => CalculatedFieldOperation::ADD->value,
                            'rightOperand' => '0',
                            'leftOperandType' => 'column',
                            'rightOperandType' => 'constant',
                        ],
                    ],
                ],
            ]);

            $query = User::query();
            (new CalculatedFieldQueryModifier)->apply($query, $report);

            expect($query->toSql())->not->toContain('`orders`.`total`');
        });

        test('FilterContext refuses a filter on an excluded column with a reason', function () {
            $filter = FieldExpression::from([
                'type' => 'field_expression',
                'data' => [
                    'field' => 'password',
                    'operator' => 'starts_with',
                    'value' => '$2y$',
                ],
            ]);

            expect(fn () => (new FilterContext)->applyFilter(User::query(), $filter, User::class))
                ->toThrow(InvalidReportDefinition::class, 'A filter uses Password, which isn\'t available for this report.');
        });

        test('FilterContext refuses a foreign table qualifier inside a relationship filter', function () {
            config()->set('data-lens.excluded_columns.models', [User::class => ['email']]);

            $alice = User::factory()->create(['email' => 'alice@secret.test']);
            $bob = User::factory()->create(['email' => 'bob@other.test']);
            Order::factory()->create(['user_id' => $alice->id]);
            Order::factory()->create(['user_id' => $bob->id]);

            $filter = RelationshipExpression::from([
                'type' => 'relationship_expression',
                'data' => [
                    'relationship' => 'orders',
                    'condition_type' => 'has',
                    'fields' => [
                        ['type' => 'field_expression', 'data' => ['field' => 'users.email', 'operator' => 'starts_with', 'value' => 'alice']],
                    ],
                ],
            ]);

            expect(fn () => (new FilterContext)->applyFilter(User::query(), $filter, User::class))
                ->toThrow(InvalidReportDefinition::class, 'A filter uses Email');
        });

        test('TableColumnBuilder drops columns targeting excluded columns', function () {
            $report = CustomReport::factory()->create([
                'data_model' => User::class,
                'columns' => [
                    [
                        'field' => 'name',
                        'label' => 'Name',
                        'type' => ColumnType::TEXT->value,
                        'classification' => ColumnClassification::SIMPLE->value,
                    ],
                    [
                        'field' => 'password',
                        'label' => 'Password',
                        'type' => ColumnType::TEXT->value,
                        'classification' => ColumnClassification::SIMPLE->value,
                    ],
                ],
            ]);

            $kept = TableColumnBuilder::keptColumnData($report);

            expect($kept->pluck('field')->all())->toBe(['name']);
        });

        test('ReportDefinitionValidator rejects fallback column referencing excluded field', function () {
            app()->setBasePath(dirname(__DIR__, 2));
            Filament::setCurrentPanel(Filament::getPanel('test'));
            DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);

            $definition = ReportDefinition::from([
                'name' => 'Fallback Leak',
                'data_model' => User::class,
                'columns' => [
                    [
                        'field' => 'fb_secret',
                        'label' => 'Secret',
                        'type' => ColumnType::TEXT->value,
                        'classification' => ColumnClassification::FALLBACK->value,
                        'fallback' => [
                            'sources' => [
                                ['type' => 'column', 'field' => 'password'],
                            ],
                        ],
                    ],
                ],
            ]);

            expect(fn () => app(ReportDefinitionValidator::class)->validate($definition, null))
                ->toThrow(InvalidReportDefinition::class, "The column Secret isn't available for this report.");
        });
    });

    describe('EXEC-02, SQLI-03, and HARDEN-01', function () {
        test('RelationshipFilterStrategy never calls ::from() on arbitrary class types', function () {
            $filter = RelationshipExpression::from([
                'type' => 'relationship_expression',
                'data' => [
                    'relationship' => 'orders',
                    'condition_type' => 'has',
                    'fields' => [
                        [
                            'type' => SideEffectProbeClass::class,
                            'data' => ['x' => 'y'],
                        ],
                    ],
                ],
            ]);

            $query = User::query();
            (new RelationshipFilterStrategy)->apply($query, $filter, User::class);

            expect(SideEffectProbeClass::$fromCalled)->toBe(0);
        });

        test('CalculatedColumn::applyToQuery sanitizes aliases and escapes columns', function () {
            $column = new CalculatedColumn(app(ColumnFormattingService::class));
            $query = Order::query();

            $columnData = new ColumnData(
                field: 'total',
                label: 'Injected',
                type: ColumnType::NUMBER,
                alias: new ColumnAliasData(alias: 'x; DROP TABLE orders --'),
                calculatedExpression: new CalculatedFieldExpression(
                    leftOperand: 'total',
                    operation: CalculatedFieldOperation::ADD,
                    rightOperand: '10',
                    leftOperandType: 'column',
                    rightOperandType: 'constant',
                ),
                classification: ColumnClassification::CALCULATED,
            );

            $available = [
                new ColumnData(
                    field: 'total',
                    label: 'Total',
                    type: ColumnType::NUMBER,
                    classification: ColumnClassification::SIMPLE,
                ),
            ];

            $column->applyToQuery($query, $columnData, $available);
            $sql = $query->toSql();

            expect($sql)->not->toContain('DROP TABLE')
                ->and($sql)->not->toContain(';');
        });

        test('SafeIdentifierEscaper rejects trailing newlines, invalid dots, and unsafe prefixes while permitting JSON paths', function (): void {
            expect(fn () => SafeIdentifierEscaper::escapeColumnName("total\n"))
                ->toThrow(InvalidArgumentException::class)
                ->and(fn () => SafeIdentifierEscaper::escapeColumnName('..total'))
                ->toThrow(InvalidArgumentException::class)
                ->and(fn () => SafeIdentifierEscaper::escapeColumnName('orders.'))
                ->toThrow(InvalidArgumentException::class)
                ->and(fn () => SafeIdentifierEscaper::escapeColumnName("meta->' OR 1=1"))
                ->toThrow(InvalidArgumentException::class)
                ->and(fn () => SafeIdentifierEscaper::generateSafeAlias('Label', 'bad;prefix'))
                ->toThrow(InvalidArgumentException::class);

            expect(SafeIdentifierEscaper::escapeColumnName('meta->shipped_at'))->toBeString();
        });
    });

    describe('CISO bypass regression tests (case-insensitive fields, summaries, aggregates, ReportWriter)', function (): void {
        test('isFieldAllowed rejects case variations and table- or relation-qualified excluded columns', function (): void {
            expect(ModelService::isFieldAllowed(User::class, 'PASSWORD'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(User::class, 'users.password'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(User::class, 'USERS.PASSWORD'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(Order::class, 'user.password'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(Order::class, 'user.PASSWORD'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(User::class, 'name'))->toBeTrue();
        });

        test('SummaryDataService blocks excluded columns and refuses to invoke forceDelete via data_get', function (): void {
            $user = User::factory()->create([
                'name' => 'Target User',
                'password' => 'super-secret-hash',
            ]);

            $report = CustomReport::factory()->createSimple([
                'creator_id' => $user->id,
                'data_model' => User::class,
                'columns' => [
                    ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
                ],
            ]);

            $summary = CustomReportSummary::create([
                'custom_report_id' => $report->id,
                'name' => 'Hostile Summary',
                'type' => 'table',
                'cache_enabled' => false,
                'configuration' => [
                    'grouping' => [
                        'columns' => [['field_name' => 'password']],
                    ],
                    'aggregations' => [
                        ['id' => 'attack', 'function' => AggregateFunction::MAX->value, 'source_column' => 'forceDelete'],
                    ],
                ],
            ]);

            $service = app(SummaryDataService::class);
            $rows = $service->getSummaryData($summary);
            $service->testRun($summary);

            // User MUST still exist (forceDelete was NEVER invoked) and password MUST NOT appear
            expect(User::query()->whereKey($user->id)->exists())->toBeTrue()
                ->and(json_encode($rows->toArray()))->not->toContain('super-secret-hash');
        });

        test('SummaryDataService applies the relationship policy to a relation named as the grouping field', function (): void {
            config()->set('data-lens.excluded_relationships', ['country']);

            $country = Country::query()->create(['name' => 'Secretland', 'code' => 'SL']);
            $user = User::factory()->create(['name' => 'Grouped User', 'country_id' => $country->id]);

            $report = CustomReport::factory()->createSimple([
                'creator_id' => $user->id,
                'data_model' => User::class,
                'columns' => [
                    ['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
                ],
            ]);

            $summary = CustomReportSummary::create([
                'custom_report_id' => $report->id,
                'name' => 'Excluded Relation Summary',
                'type' => 'table',
                'cache_enabled' => false,
                'configuration' => [
                    'grouping' => ['columns' => [['field_name' => 'country']]],
                    'aggregations' => [['id' => 'count', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'name']],
                ],
            ]);

            $rows = app(SummaryDataService::class)->getSummaryData($summary);

            expect(json_encode($rows->toArray()))->not->toContain('Secretland');
        });

        test('SummaryDataService groups by collection selectors through the guarded reader', function (string $dataModel, string $path, array $expected, array $absent): void {
            $user = User::factory()->create(['name' => json_encode(['region' => 'north-region'])]);
            Order::factory()->create(['user_id' => $user->id, 'status' => 'alpha-status']);
            Order::factory()->create(['user_id' => $user->id, 'status' => 'omega-status']);

            $report = CustomReport::factory()->createSimple([
                'creator_id' => $user->id,
                'data_model' => $dataModel,
                'columns' => [
                    ['field' => 'id', 'label' => 'ID', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
                ],
            ]);

            $summary = CustomReportSummary::create([
                'custom_report_id' => $report->id,
                'name' => 'Selector Summary',
                'type' => 'table',
                'cache_enabled' => false,
                'configuration' => [
                    'grouping' => ['columns' => [['field_name' => $path]]],
                    'aggregations' => [['id' => 'count', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'id']],
                ],
            ]);

            $rows = json_encode(app(SummaryDataService::class)->getSummaryData($summary)->toArray());

            expect($rows)->toContain(...$expected);

            foreach ($absent as $value) {
                expect($rows)->not->toContain($value);
            }
        })->with([
            'wildcard' => [User::class, 'orders.*.status', ['alpha-status', 'omega-status'], []],
            'first' => [User::class, 'orders.{first}.status', ['alpha-status'], ['omega-status']],
            'last' => [User::class, 'orders.{last}.status', ['omega-status'], ['alpha-status']],
            'array-cast attribute mid-path' => [ArrayCastUserOrder::class, 'user.name.region', ['"user_name_region":"north-region"'], []],
        ]);

        test('SummaryDataService applies exclusions added between two runs on the same instance', function (string $exclusionKey, mixed $exclusion): void {
            $user = User::factory()->create(['name' => 'Memo User']);
            Order::factory()->create(['user_id' => $user->id, 'status' => 'memo-status']);

            $report = CustomReport::factory()->createSimple([
                'creator_id' => $user->id,
                'data_model' => User::class,
                'columns' => [
                    ['field' => 'id', 'label' => 'ID', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
                ],
            ]);

            $summary = CustomReportSummary::create([
                'custom_report_id' => $report->id,
                'name' => 'Memo Summary',
                'type' => 'table',
                'cache_enabled' => false,
                'configuration' => [
                    'grouping' => ['columns' => [['field_name' => 'orders.{first}.status']]],
                    'aggregations' => [['id' => 'count', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'id']],
                ],
            ]);

            $service = app(SummaryDataService::class);

            expect(json_encode($service->getSummaryData($summary)->toArray()))->toContain('memo-status');

            config()->set($exclusionKey, $exclusion);

            expect(json_encode($service->getSummaryData($summary)->toArray()))->not->toContain('memo-status');
        })->with([
            'excluded column' => ['data-lens.excluded_columns.models', [Order::class => ['status']]],
            'excluded relationship' => ['data-lens.excluded_relationships', ['orders']],
            'excluded model' => ['data-lens.excluded_models', [Order::class]],
        ]);

        test('SummaryDataService keeps guard results apart within one run', function (string $dataModel, Closure $seed, array $groupFields, array $expected, array $absent): void {
            $seed();

            $report = CustomReport::factory()->createSimple([
                'creator_id' => User::factory()->create()->id,
                'data_model' => $dataModel,
                'columns' => [
                    ['field' => 'id', 'label' => 'ID', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
                ],
            ]);

            $summary = CustomReportSummary::create([
                'custom_report_id' => $report->id,
                'name' => 'Memo Key Summary',
                'type' => 'table',
                'cache_enabled' => false,
                'configuration' => [
                    'grouping' => ['columns' => array_map(fn (string $field): array => ['field_name' => $field], $groupFields)],
                    'aggregations' => [['id' => 'count', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'id']],
                ],
            ]);

            $rows = json_encode(app(SummaryDataService::class)->getSummaryData($summary)->toArray());

            expect($rows)->toContain(...$expected);

            foreach ($absent as $value) {
                expect($rows)->not->toContain($value);
            }
        })->with([
            'same field name on two models' => [
                User::class,
                function (): void {
                    config()->set('data-lens.excluded_columns.models', [Country::class => ['name']]);
                    $country = Country::query()->create(['name' => 'hidden-country-name', 'code' => 'HC']);
                    User::factory()->create(['name' => 'visible-user-name', 'country_id' => $country->id]);
                },
                ['name', 'country.name'],
                ['visible-user-name'],
                ['hidden-country-name'],
            ],
            'same relation reaching two morph targets' => [
                SingleTargetPayable::class,
                function (): void {
                    foreach ([PayableTargetA::query()->create(['name' => 'allowed-target-name']), PayableTargetB::query()->create(['name' => 'refused-target-name'])] as $target) {
                        (new SingleTargetPayable)->payeeable()->associate($target)->save();
                    }
                },
                ['payeeable@' . PayableTargetA::class . '.name', 'payeeable@' . PayableTargetB::class . '.name'],
                ['allowed-target-name'],
                ['refused-target-name'],
            ],
            'same segment as a relation and an excluded column' => [
                SingleTargetPayable::class,
                function (): void {
                    config()->set('data-lens.excluded_columns.models', [PayableTargetA::class => ['email']]);
                    $target = PayableTargetA::query()->create(['name' => 'related-target-name', 'email' => 'hidden-target-email']);
                    (new SingleTargetPayable)->payeeable()->associate($target)->save();
                },
                ['email.name', 'payeeable@' . PayableTargetA::class . '.email'],
                ['related-target-name'],
                ['hidden-target-email'],
            ],
            'same morph segment refused on one model and allowed on another' => [
                SingleTargetPayable::class,
                function (): void {
                    $target = PayableTargetB::query()->create(['name' => 'target-read-through-payable']);
                    (new SingleTargetPayable)->payeeable()->associate($target)->save();
                },
                ['payeeable@' . PayableTargetB::class . '.name', 'sibling.payeeable@' . PayableTargetB::class . '.name'],
                ['target-read-through-payable'],
                [],
            ],
            'untargeted morph ending at an allowed and an excluded model' => [
                Payable::class,
                function (): void {
                    config()->set('data-lens.excluded_models', [PayableTargetB::class]);

                    foreach ([PayableTargetA::query()->create(['name' => 'allowed-model-name']), PayableTargetB::query()->create(['name' => 'excluded-model-name'])] as $target) {
                        (new Payable)->payeeable()->associate($target)->save();
                    }
                },
                ['payeeable'],
                ['allowed-model-name'],
                ['excluded-model-name'],
            ],
        ]);

        test('AggregateFilterStrategy refuses excluded related columns with a reason (HAVING oracle prevention)', function (): void {
            $user = User::factory()->create(['password' => 'zzzz-secret']);
            Order::factory()->create(['user_id' => $user->id, 'status' => 'paid', 'total' => 50]);

            $filter = AggregateFilterExpression::from([
                'type' => 'aggregate_expression',
                'data' => [
                    'relationship' => 'user',
                    'aggregate_function' => 'max',
                    'field' => 'PASSWORD',
                    'operator' => 'greater_than',
                    'value' => 'a',
                ],
            ]);

            expect(fn () => (new AggregateFilterStrategy)->apply(Order::query(), $filter, Order::class))
                ->toThrow(InvalidReportDefinition::class, 'A filter uses Password');
        });

        test('AggregateQueryModifier skips excluded aggregate columns before emitting SQL subqueries', function (): void {
            config()->set('data-lens.excluded_columns.models', [
                Order::class => ['total'],
            ]);

            $report = CustomReport::factory()->create([
                'data_model' => User::class,
                'columns' => [
                    [
                        'field' => 'TOTAL',
                        'relationship' => 'orders',
                        'label' => 'Leaked Total',
                        'type' => ColumnType::NUMBER->value,
                        'classification' => ColumnClassification::AGGREGATE->value,
                        'aggregateFunction' => AggregateFunction::MAX->value,
                    ],
                ],
            ]);

            $query = User::query();
            (new AggregateQueryModifier)->apply($query, $report);

            expect(strtolower($query->toSql()))->not->toContain('max(');
        });

        test('ReportDefinitionValidator rejects hostile summary fields even without a FilterAllowlist', function (): void {
            $user = User::factory()->create(['name' => 'Protected']);

            $definition = new ReportDefinition(
                dataModel: User::class,
                columns: [
                    new ColumnData(
                        field: 'name',
                        label: 'Name',
                        type: ColumnType::TEXT,
                        classification: ColumnClassification::SIMPLE,
                    ),
                ],
                filterGroups: [],
                summaries: [
                    new SummaryDefinition(
                        id: null,
                        name: 'Bad Summary',
                        configuration: [
                            'grouping' => ['columns' => [['field_name' => 'name']]],
                            'aggregations' => [
                                ['id' => 'del', 'function' => AggregateFunction::MAX->value, 'source_column' => 'forceDelete'],
                            ],
                        ],
                    ),
                ],
            );

            expect(fn () => app(ReportDefinitionValidator::class)->validate($definition, null))
                ->toThrow(InvalidReportDefinition::class);

            expect(User::query()->whereKey($user->id)->exists())->toBeTrue();
        });
    });

    describe('Review follow-ups', function (): void {
        test('an untyped method that chains a destructive call onto a relation is never invoked', function (string $method): void {
            $order = Order::factory()->create();
            $item = OrderItem::factory()->create(['order_id' => $order->id]);
            $probe = ProbeOrderModel::query()->findOrFail($order->id);

            ModelService::resolveRelation($probe, $method, useProvidedInstance: true);

            expect(OrderItem::query()->whereKey($item->id)->exists())->toBeTrue()
                ->and(ModelService::isRelationMethod(ProbeOrderModel::class, $method))->toBeFalse();
        })->with(['purgeItems', 'purgeItemsThroughBuilder']);

        test('untyped methods that delegate to each other are rejected without recursing forever', function (): void {
            expect(ModelService::isRelationMethod(ProbeOrderModel::class, 'loopingRelationA'))->toBeFalse()
                ->and(ModelService::isRelationMethod(ProbeOrderModel::class, 'loopingRelationB'))->toBeFalse()
                ->and(ModelService::isRelationMethod(ProbeOrderModel::class, 'delegatedItems'))->toBeTrue();
        });

        test('an untyped relation with query constraints is still recognized', function (): void {
            expect(ModelService::isRelationMethod(ProbeOrderModel::class, 'positiveItems'))->toBeTrue()
                ->and(ModelService::resolveRelation(ProbeOrderModel::class, 'positiveItems'))->toBeInstanceOf(HasMany::class);
        });

        test('a summary applies the relationship policy to a relation registered with resolveRelationUsing', function (): void {
            DynamicRelationUser::resolveRelationUsing('hiddenOrders', fn (User $user): HasMany => $user->hasMany(Order::class, 'user_id'));
            config()->set('data-lens.excluded_relationships', ['hiddenOrders']);

            $user = User::factory()->create();
            Order::factory()->create(['user_id' => $user->id, 'status' => 'dynamic-secret-status']);

            $report = CustomReport::factory()->createSimple([
                'creator_id' => $user->id,
                'data_model' => DynamicRelationUser::class,
                'columns' => [
                    ['field' => 'id', 'label' => 'ID', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
                ],
            ]);

            $summary = CustomReportSummary::create([
                'custom_report_id' => $report->id,
                'name' => 'Dynamic Relation Summary',
                'type' => 'table',
                'cache_enabled' => false,
                'configuration' => [
                    'grouping' => ['columns' => [['field_name' => 'hiddenOrders']]],
                    'aggregations' => [['id' => 'count', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'id']],
                ],
            ]);

            expect(json_encode(app(SummaryDataService::class)->getSummaryData($summary)->toArray()))->not->toContain('dynamic-secret-status');
        });

        test('a summary grouped by a relation leaves out the related model\'s excluded columns', function (string $relation, array $exclusions, Closure $seed, string $visible, string $hidden): void {
            config()->set('data-lens.excluded_columns.models', $exclusions);

            $user = $seed();

            $report = CustomReport::factory()->createSimple([
                'creator_id' => $user->id,
                'data_model' => User::class,
                'columns' => [
                    ['field' => 'id', 'label' => 'ID', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
                ],
            ]);

            $summary = CustomReportSummary::create([
                'custom_report_id' => $report->id,
                'name' => 'Relation Summary',
                'type' => 'table',
                'cache_enabled' => false,
                'configuration' => [
                    'grouping' => ['columns' => [['field_name' => $relation]]],
                    'aggregations' => [['id' => 'count', 'function' => AggregateFunction::COUNT->value, 'source_column' => 'id']],
                ],
            ]);

            $rows = json_encode(app(SummaryDataService::class)->getSummaryData($summary)->toArray());

            expect($rows)->toContain($visible)->not->toContain($hidden);
        })->with([
            'single related model' => [
                'country',
                [Country::class => ['code']],
                fn (): User => User::factory()->create(['country_id' => Country::query()->create(['name' => 'visible-country', 'code' => 'HIDDENCODE'])->id]),
                'visible-country',
                'HIDDENCODE',
            ],
            'related collection' => [
                'orders',
                [Order::class => ['status']],
                function (): User {
                    $user = User::factory()->create();
                    Order::factory()->create(['user_id' => $user->id, 'status' => 'hidden-order-status', 'total' => 4321.5]);

                    return $user;
                },
                '4321.5',
                'hidden-order-status',
            ],
        ]);

        test('a custom field reached through a relationship follows the relationship and model exclusions', function (): void {
            config()->set('data-lens.excluded_relationships', ['user']);

            expect(ModelService::isFieldAllowed(Order::class, 'user.custom_fields::code'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(Order::class, 'user.custom_fields__code'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(Order::class, 'items.custom_fields::code'))->toBeTrue()
                ->and(ModelService::isFieldAllowed(Order::class, 'custom_fields::code'))->toBeTrue();

            config()->set('data-lens.excluded_relationships', []);
            config()->set('data-lens.excluded_models', [User::class]);

            expect(ModelService::isFieldAllowed(Order::class, 'user.custom_fields::code'))->toBeFalse();
        });

        test('FilterContext refuses a custom field reached through an excluded relationship', function (): void {
            config()->set('data-lens.excluded_relationships', ['user']);

            $filter = FieldExpression::from([
                'type' => 'field_expression',
                'data' => ['field' => 'user.custom_fields::code', 'operator' => 'equals', 'value' => 'x'],
            ]);

            expect(fn () => (new FilterContext)->applyFilter(Order::query(), $filter, Order::class))
                ->toThrow(InvalidReportDefinition::class);
        });

        test('CalculatedColumn::applyToQuery never selects an excluded operand', function (bool $offered): void {
            $query = User::query();

            $columnData = new ColumnData(
                field: 'calc',
                label: 'Calc',
                type: ColumnType::NUMBER,
                calculatedExpression: new CalculatedFieldExpression(
                    leftOperand: 'password',
                    operation: CalculatedFieldOperation::ADD,
                    rightOperand: '1',
                    leftOperandType: 'column',
                    rightOperandType: 'constant',
                ),
                classification: ColumnClassification::CALCULATED,
            );

            $available = $offered
                ? [new ColumnData(field: 'password', label: 'Password', type: ColumnType::TEXT, classification: ColumnClassification::SIMPLE)]
                : [];

            (new CalculatedColumn(app(ColumnFormattingService::class)))->applyToQuery($query, $columnData, $available);

            expect($query->toSql())->not->toContain('password');
        })->with(['offered as a column' => [true], 'not offered' => [false]]);

        test('CalculatedColumn::applyToQuery reads a relation operand from its relation, never from the base table', function (array $exclusions, bool $expectsBuyerId): void {
            config()->set('data-lens.excluded_relationships', $exclusions);

            User::factory()->count(3)->create();
            $buyer = User::factory()->create();
            $order = Order::factory()->create(['user_id' => $buyer->id]);
            expect($order->id)->not->toBe($buyer->id);

            $query = Order::query()->whereKey($order->id);

            $columnData = new ColumnData(
                field: 'calc',
                label: 'Calc',
                type: ColumnType::NUMBER,
                calculatedExpression: new CalculatedFieldExpression(
                    leftOperand: 'id',
                    operation: CalculatedFieldOperation::ADD,
                    rightOperand: '1',
                    leftOperandType: 'column',
                    rightOperandType: 'constant',
                ),
                classification: ColumnClassification::CALCULATED,
            );

            $available = [new ColumnData(field: 'id', label: 'Buyer ID', type: ColumnType::NUMBER, relationship: 'user', classification: ColumnClassification::SIMPLE)];

            (new CalculatedColumn(app(ColumnFormattingService::class)))->applyToQuery($query, $columnData, $available);

            $value = $query->toBase()->value('calculated_calc');

            expect($value === null ? null : (int) $value)->toBe($expectsBuyerId ? $buyer->id + 1 : null);
        })->with([
            'allowed relation' => [[], true],
            'excluded relation' => [['user'], false],
        ]);

        test('a COUNT_DISTINCT aggregate beside a calculated column honours the relationship policy', function (): void {
            config()->set('data-lens.excluded_relationships', ['orders']);

            $user = User::factory()->create();
            Order::factory()->count(3)->create(['user_id' => $user->id]);

            $aggregate = new ColumnData(
                field: 'id',
                label: 'Distinct Orders',
                type: ColumnType::NUMBER,
                aggregateFunction: AggregateFunction::COUNT_DISTINCT,
                relationship: 'orders',
                classification: ColumnClassification::AGGREGATE,
            );

            $calculated = new ColumnData(
                field: 'two',
                label: 'Two',
                type: ColumnType::NUMBER,
                calculatedExpression: new CalculatedFieldExpression(
                    leftOperand: '1',
                    operation: CalculatedFieldOperation::ADD,
                    rightOperand: '1',
                    leftOperandType: 'constant',
                    rightOperandType: 'constant',
                ),
                classification: ColumnClassification::CALCULATED,
            );

            $report = CustomReport::factory()->create([
                'data_model' => User::class,
                'columns' => [$aggregate, $calculated],
            ]);

            $query = User::query();
            (new CalculatedFieldQueryModifier)->apply($query, $report);

            $row = $query->whereKey($user->id)->toBase()->first();
            $alias = AggregateColumnNaming::alias($aggregate, [$aggregate, $calculated]);

            expect(array_key_exists($alias, (array) $row) ? $row->{$alias} : null)->toBeNull();
        });

        test('a calculated column reads the alias its query selected', function (string $alias, bool $viaReportModifier): void {
            $user = User::factory()->create();

            $columnData = new ColumnData(
                field: 'two',
                label: 'Two',
                type: ColumnType::NUMBER,
                calculatedExpression: new CalculatedFieldExpression(
                    leftOperand: '1',
                    operation: CalculatedFieldOperation::ADD,
                    rightOperand: '1',
                    leftOperandType: 'constant',
                    rightOperandType: 'constant',
                ),
                classification: ColumnClassification::CALCULATED,
                alias: new ColumnAliasData(alias: $alias),
            );

            $calculatedColumn = new CalculatedColumn(app(ColumnFormattingService::class));
            $query = User::query();

            if ($viaReportModifier) {
                $report = CustomReport::factory()->create(['data_model' => User::class, 'columns' => [$columnData]]);
                (new CalculatedFieldQueryModifier)->apply($query, $report);
            } else {
                $calculatedColumn->applyToQuery($query, $columnData, []);
            }

            $row = (array) $query->whereKey($user->id)->toBase()->first();
            $name = $calculatedColumn->make(new User, $columnData)->getName();

            expect($row[$name] ?? null)->toEqual(2);
        })->with([
            'punctuation, applyToQuery' => ['Profit %', false],
            'punctuation, report' => ['Profit %', true],
            'long, applyToQuery' => [str_repeat('a', 70), false],
            'long, report' => [str_repeat('a', 70), true],
        ]);

        test('an aggregate condition qualified with a schema-qualified related table is kept, other prefixes are not', function (): void {
            $condition = fn (string $field, int $value): array => [
                'type' => 'field_expression',
                'data' => ['field' => $field, 'operator' => 'equals', 'value' => $value],
            ];

            $query = SchemaQualifiedOrder::query();

            (new ConditionApplicator)->applyNestedConditions($query, [[
                'type' => 'filter_group',
                'data' => [
                    'logic_operator' => 'and',
                    'conditions' => [
                        $condition('sales.orders.total', 5),
                        $condition('sales.orders.meta.total', 6),
                        $condition('other.orders.total', 7),
                    ],
                ],
            ]], 'and', SchemaQualifiedOrder::class);

            $sql = $query->toSql();

            expect($sql)->toContain('`sales`.`orders`.`total`')
                ->and(substr_count($sql, '`total`'))->toBe(1)
                ->and($query->getBindings())->toHaveCount(1);
        });

        test('the filter outline accepts the * field only for COUNT', function (string $function, bool $accepted): void {
            $data = ['relationship' => 'orders', 'aggregate_function' => $function, 'field' => '*'];

            expect(invade(FilterOutlineField::make('filters'))->aggregateUsesOnlyAvailableFields($data, User::class))->toBe($accepted);
        })->with([
            'COUNT' => ['COUNT', true],
            'SUM' => ['SUM', false],
            'COUNT_DISTINCT' => ['COUNT_DISTINCT', false],
        ]);

        test('morph targets are cached per panel, so one panel\'s model exclusions never leak into another', function (bool $strictFirst): void {
            $strict = Panel::make()->id('strict-morph')->path('strict-morph')
                ->plugin(DataLensPlugin::make()->excludeModel(PayableTargetB::class));
            $open = Panel::make()->id('open-morph')->path('open-morph')->plugin(DataLensPlugin::make());

            Filament::registerPanel(fn (): Panel => $strict);
            Filament::registerPanel(fn (): Panel => $open);

            $optionsIn = function (Panel $panel): array {
                Filament::setCurrentPanel($panel);

                return array_keys(MorphTargetResolver::optionsFor(Payable::class, 'payeeable'));
            };

            [$strictOptions, $openOptions] = $strictFirst
                ? [$optionsIn($strict), $optionsIn($open)]
                : array_reverse([$optionsIn($open), $optionsIn($strict)]);

            expect($strictOptions)->toBe([PayableTargetA::class])
                ->and($openOptions)->toBe([PayableTargetA::class, PayableTargetB::class]);

            Filament::setCurrentPanel($open);
            expect(MorphTargetResolver::isAllowedTarget(Payable::class, 'payeeable', PayableTargetB::class))->toBeTrue();
        })->with(['strict panel first' => [true], 'open panel first' => [false]]);

        test('a model include lifts a package-default column exclusion for that model only, never a configured global one', function (): void {
            config()->set('data-lens.excluded_columns.global', [...(array) config('data-lens.excluded_columns.global'), 'salary']);

            $panel = Panel::make()->id('model-include')->path('model-include')->plugin(
                DataLensPlugin::make()
                    ->includeColumns(['api_key', 'salary', 'access_token'], User::class)
                    ->excludeColumn('access_token'),
            );

            Filament::registerPanel(fn (): Panel => $panel);
            Filament::setCurrentPanel($panel);

            expect(ModelService::isFieldAllowed(User::class, 'api_key'))->toBeTrue()
                ->and(ModelService::isFieldAllowed(User::class, 'API_KEY'))->toBeTrue()
                ->and(ModelService::isFieldAllowed(Order::class, 'api_key'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(User::class, 'refresh_token'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(User::class, 'salary'))->toBeFalse()
                ->and(ModelService::isFieldAllowed(User::class, 'access_token'))->toBeFalse();
        });

        test('untyped local-variable, local-scope and when/unless relations are rejected without being called', function (string $method): void {
            ProbeOrderModel::$dangerousMethodCalls = 0;

            expect(ModelService::isRelationMethod(ProbeOrderModel::class, $method))->toBeFalse()
                ->and(ModelService::resolveRelation(ProbeOrderModel::class, $method))->toBeNull()
                ->and(ModelService::isRelationshipAllowed(ProbeOrderModel::class, $method))->toBeFalse()
                ->and(ProbeOrderModel::$dangerousMethodCalls)->toBe(0);
        })->with(['local variable' => ['localVariableItems'], 'local scope' => ['scopedItems'], 'when chain' => ['conditionalItems']]);

        test('a column on an excluded relationship is refused with a readable message', function (): void {
            config()->set('data-lens.excluded_relationships', ['user']);
            test()->actingAs(User::factory()->create());

            $component = Livewire::test(CreateCustomReport::class)
                ->set('data.name', 'Relationship Report')
                ->set('data.data_model', Post::class)
                ->set('data.columns', ['uuid-simple' => [
                    'field' => 'name',
                    'label' => 'Author',
                    'type' => ColumnType::TEXT->value,
                    'relationship' => 'user',
                    'classification' => ColumnClassification::SIMPLE->value,
                    'settings' => ['classification' => ColumnClassification::SIMPLE->value],
                    'format' => [],
                    'fallback' => null,
                ]])
                ->call('create');

            expect($component->errors()->get('data.columns.uuid-simple.relationship'))
                ->toBe(["This relationship isn't available for this report."]);
        });

        test('a stale fallback source renders NULL and the builder path still refuses it', function (string $configKey, array $excluded, array $source): void {
            config()->set($configKey, $excluded);
            app()->setBasePath(dirname(__DIR__, 2));
            Filament::setCurrentPanel(Filament::getPanel('test'));
            DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models']);

            $definition = FallbackDefinition::from(['sources' => [$source, ['type' => 'literal', 'literal' => 'none']], 'treat_blank_as_missing' => false]);

            expect(FallbackExpressionCompiler::compile($definition, new Order, ColumnType::TEXT, 'mysql')->sql)->toBe('?');

            $report = ReportDefinition::from([
                'name' => 'Stale Fallback',
                'data_model' => Order::class,
                'columns' => [[
                    'field' => 'fb_stale',
                    'label' => 'Stale',
                    'type' => ColumnType::TEXT->value,
                    'classification' => ColumnClassification::FALLBACK->value,
                    'fallback' => ['sources' => [$source, ['type' => 'literal', 'literal' => 'none']]],
                ]],
            ]);

            expect(fn () => app(ReportDefinitionValidator::class)->validate($report, null))
                ->toThrow(InvalidReportDefinition::class, "The column Stale isn't available for this report.");
        })->with([
            'excluded column' => ['data-lens.excluded_columns.global', ['status'], ['type' => 'column', 'field' => 'status']],
            'excluded relationship' => ['data-lens.excluded_relationships', ['user'], ['type' => 'column', 'relationship' => 'user', 'field' => 'name']],
        ]);

        test('a morph branch column never reads an undeclared target', function (): void {
            $target = PayableTargetB::query()->create(['name' => 'undeclared-target-name']);
            $payable = new SingleTargetPayable;
            $payable->payeeable()->associate($target)->save();

            $columnData = new ColumnData(
                field: 'name',
                label: 'Name',
                type: ColumnType::TEXT,
                relationship: 'payeeable@' . PayableTargetB::class,
                classification: ColumnClassification::SIMPLE,
            );

            $column = TextColumn::make('probe')->table(Table::make(new MinimalTableProvider));
            app(TableColumnConfigurator::class)->configure(new SingleTargetPayable, $column, $columnData);

            expect($column->record(SingleTargetPayable::query()->findOrFail($payable->id))->getState())->not->toBe('undeclared-target-name');
        });

        test('summary relationship traversal still works when the base model uses a column allowlist', function (): void {
            config()->set('data-lens.included_columns.models', [
                Order::class => ['status', 'total'],
                User::class => ['name'],
            ]);

            $owner = User::factory()->create(['name' => 'Allowed Buyer', 'password' => 'secret-pw']);
            $order = Order::factory()->create(['user_id' => $owner->id, 'status' => 'completed', 'total' => 42]);
            $order->load('user');

            $service = app(SummaryDataService::class);
            $extract = new ReflectionMethod($service, 'extractFieldValue');

            expect($extract->invoke($service, $order, 'user.name'))->toBe('Allowed Buyer')
                ->and($extract->invoke($service, $order, 'user.password'))->toBeNull()
                ->and($extract->invoke($service, $order, 'forceDelete'))->toBeNull();
        });
    });
});
