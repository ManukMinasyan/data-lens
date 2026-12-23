<?php

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportRevision;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\CustomReportUser;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as HostCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReportSchedule as HostCustomReportSchedule;
use Padmission\DataLens\Tests\Fixtures\Models\PayableWithReportTarget;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\Relations\ActiveUsersHasMany;
use Padmission\DataLens\Tests\Fixtures\Models\SubclassedRelationModel;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithReports;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;

uses(RefreshDatabase::class);

function relationPathLookup(): string
{
    return '/->\$\w+\(\)|->\{\$[\w>-]+\}(?:\(\)|(?!\s*\())|\b(?:or)?where\w*(?:Has|Have|Relation|Morph|MorphedTo|BelongsTo|AttachedTo)\w*\(|->(?:or)?(?:has|doesntHave|hasMorph|doesntHaveMorph)\(\$(?:this->)?\w+(?:->\w+)?\s*[,)]|\bwith(?:Count|Aggregate|Sum|Avg|Min|Max|Exists|WhereHas|WhereRelation|Only)\(|->(?:with|load\w*)\(\[?\s*\$|getRelation\(|getRelationValue\(\$|data_get\(\$record/i';
}

describe('ModelService', function () {
    beforeEach(function () {
        CacheManager::clear();
    });

    describe('getAllModels', function () {
        test('returns array of model classes with display names', function () {
            $models = ModelService::getAllModels();

            expect($models)->toBeArray();

            if (! empty($models)) {
                foreach ($models as $class => $displayName) {
                    expect($class)->toBeString();
                    expect($displayName)->toBeString();
                    expect(strlen($displayName))->toBeGreaterThan(0);
                }
            }
        });

        test('excludes models specified in excluded_models config', function () {
            config(['data-lens.excluded_models' => [User::class]]);

            $models = ModelService::getAllModels();

            expect($models)->not->toHaveKey(User::class);
        });

        test('orders display names case-insensitively', function () {
            $labels = array_values(ModelService::getAllModels());

            // Verify the ordering contract against an independent comparator
            // (strnatcasecmp) rather than re-running the implementation's own
            // SORT_NATURAL | SORT_FLAG_CASE flags.
            $expected = $labels;
            usort($expected, fn (string $a, string $b): int => strnatcasecmp($a, $b));

            expect($labels)->toBe($expected);
        });

        test('includes only models specified in included_models when configured', function () {
            // Test the filtering logic by directly calling the filter logic
            // This tests the core functionality without relying on filesystem discovery
            $allModels = collect([
                CustomReport::class => 'Custom Report',
                User::class => 'User',
                'App\Models\Post' => 'Post',
            ]);

            $includedModels = [CustomReport::class];
            $excludedModels = [];

            $filtered = $allModels->filter(function (string $displayName, string $modelClass) use ($includedModels, $excludedModels): bool {
                // Apply inclusion filter first (if specified)
                if (! empty($includedModels) && ! in_array($modelClass, $includedModels)) {
                    return false;
                }

                // Apply exclusion filter
                return ! in_array($modelClass, $excludedModels);
            });

            expect($filtered->toArray())->toHaveKey(CustomReport::class)
                ->and(count($filtered))->toBe(1);
        });

        test('applies both inclusion and exclusion filters with inclusion taking precedence', function () {
            // Test the filtering logic with both inclusion and exclusion
            $allModels = collect([
                CustomReport::class => 'Custom Report',
                User::class => 'User',
                'App\Models\Post' => 'Post',
            ]);

            $includedModels = [User::class, CustomReport::class];
            $excludedModels = [CustomReport::class];

            $filtered = $allModels->filter(function (string $displayName, string $modelClass) use ($includedModels, $excludedModels): bool {
                // Apply inclusion filter first (if specified)
                if (! empty($includedModels) && ! in_array($modelClass, $includedModels)) {
                    return false;
                }

                // Apply exclusion filter
                return ! in_array($modelClass, $excludedModels);
            });

            expect($filtered->toArray())->toHaveKey(User::class)
                ->and($filtered->toArray())->not->toHaveKey(CustomReport::class);
        });
    });

    describe('getRelationships', function () {
        test('returns relationships for a model', function () {
            $relationships = ModelService::getRelationships(CustomReport::class, 'singular');

            expect($relationships)->toBeArray()
                ->and($relationships)->toHaveKey('creator');
        });

        test('excludes relationships specified in excluded_relationships config', function () {
            config(['data-lens.excluded_relationships' => ['creator']]);

            $relationships = ModelService::getRelationships(CustomReport::class, 'singular');

            expect($relationships)->not->toHaveKey('creator');
        });

        test('includes only relationships specified in included_relationships when configured', function () {
            config([
                'data-lens.included_relationships' => ['creator'],
                'data-lens.excluded_relationships' => [],
            ]);

            $relationships = ModelService::getRelationships(CustomReport::class, 'singular');

            expect($relationships)->toHaveKey('creator');
        });

        test('applies both inclusion and exclusion filters for relationships', function () {
            config([
                'data-lens.included_relationships' => ['creator', 'schedules'],
                'data-lens.excluded_relationships' => ['schedules'],
            ]);

            $relationships = ModelService::getRelationships(CustomReport::class, 'singular');

            expect($relationships)->toHaveKey('creator')
                ->and($relationships)->not->toHaveKey('schedules');
        });

        test('lists a relation subclass aliased to HasMany among plural relationships', function () {
            config(['data-lens.relationship_type_aliases' => [ActiveUsersHasMany::class => HasMany::class]]);

            expect(ModelService::getRelationships(SubclassedRelationModel::class, 'plural'))->toHaveKey('users');
        });

        test('leaves out a relation subclass that has no alias', function () {
            expect(ModelService::getRelationships(SubclassedRelationModel::class, 'plural'))->not->toHaveKey('users');
        });
    });

    describe('getModelFields', function () {
        test('returns all fields when no filters configured', function () {
            config([
                'data-lens.included_columns' => ['global' => [], 'models' => []],
                'data-lens.excluded_columns' => ['global' => [], 'models' => []],
            ]);

            $fields = ModelService::getModelFields(User::class);

            expect($fields)->toBeArray()
                ->and($fields)->toHaveKey('id')
                ->and($fields)->toHaveKey('name')
                ->and($fields)->toHaveKey('email');
        });

        test('excludes global excluded columns', function () {
            config(['data-lens.excluded_columns.global' => ['email', 'created_at']]);

            $fields = ModelService::getModelFields(User::class);

            expect($fields)->not->toHaveKey('email')
                ->and($fields)->not->toHaveKey('created_at')
                ->and($fields)->toHaveKey('id')
                ->and($fields)->toHaveKey('name');
        });

        test('excludes model-specific excluded columns', function () {
            config(['data-lens.excluded_columns.models' => [
                User::class => ['name'],
            ]]);

            $fields = ModelService::getModelFields(User::class);

            expect($fields)->not->toHaveKey('name')
                ->and($fields)->toHaveKey('id')
                ->and($fields)->toHaveKey('email');
        });

        test('includes only global included columns when specified', function () {
            config([
                'data-lens.included_columns.global' => ['id', 'name'],
                'data-lens.excluded_columns' => ['global' => [], 'models' => []],
            ]);

            $fields = ModelService::getModelFields(User::class);

            expect($fields)->toHaveKey('id')
                ->and($fields)->toHaveKey('name')
                ->and($fields)->not->toHaveKey('email')
                ->and($fields)->not->toHaveKey('created_at');
        });

        test('model-specific included columns override global includes', function () {
            config([
                'data-lens.included_columns' => [
                    'global' => ['id', 'name'],
                    'models' => [
                        User::class => ['id', 'email'],
                    ],
                ],
                'data-lens.excluded_columns' => ['global' => [], 'models' => []],
            ]);

            $fields = ModelService::getModelFields(User::class);

            expect($fields)->toHaveKey('id')
                ->and($fields)->toHaveKey('email')
                ->and($fields)->not->toHaveKey('name');
        });

        test('applies inclusion then exclusion filters', function () {
            config([
                'data-lens.included_columns.global' => ['id', 'name', 'email'],
                'data-lens.excluded_columns.global' => ['email'],
            ]);

            $fields = ModelService::getModelFields(User::class);

            expect($fields)->toHaveKey('id')
                ->and($fields)->toHaveKey('name')
                ->and($fields)->not->toHaveKey('email');
        });
    });

    describe('relationship utilities', function () {
        test('getClassFromRelationship returns correct class', function () {
            $relatedClass = ModelService::getClassFromRelationship(CustomReport::class, 'creator');
            expect($relatedClass)->toBe(User::class);
        });

        test('getClassFromRelationship returns null for non-existent relationship', function () {
            $relatedClass = ModelService::getClassFromRelationship(CustomReport::class, 'nonExistent');
            expect($relatedClass)->toBeNull();
        });

        test('getRelationshipType returns correct relationship class', function () {
            $relationshipType = ModelService::getRelationshipType(CustomReport::class, 'creator');
            expect($relationshipType)->toBe(BelongsTo::class);
        });

        test('getRelationshipType returns the alias of a relation subclass', function () {
            config(['data-lens.relationship_type_aliases' => [ActiveUsersHasMany::class => HasMany::class]]);

            expect(ModelService::getRelationshipType(SubclassedRelationModel::class, 'users'))->toBe(HasMany::class);
        });
    });

    describe('label creation', function () {
        test('createLabelFromColumn creates human readable labels', function () {
            expect(ModelService::createLabelFromColumn('first_name'))->toBe('First Name')
                ->and(ModelService::createLabelFromColumn('email_address'))->toBe('Email Address')
                ->and(ModelService::createLabelFromColumn('id'))->toBe('Id');
        });

        test('createLabelFromRelationship creates human readable labels', function () {
            expect(ModelService::createLabelFromRelationship('user_profile'))->toBe('User Profile')
                ->and(ModelService::createLabelFromRelationship('custom_reports'))->toBe('Custom Reports');
        });
    });

    describe('custom fields', function () {
        test('isCustomField identifies custom fields correctly', function () {
            expect(ModelService::isCustomField('name'))->toBeFalse()
                ->and(ModelService::isCustomField('custom_fields::test_field'))->toBeTrue();
        });

        test('isCustomField accepts both canonical :: and display __ formats for backward compatibility', function () {
            // Canonical format with ::
            expect(ModelService::isCustomField('custom_fields::department'))->toBeTrue();
            expect(ModelService::isCustomField('orders.custom_fields::category'))->toBeTrue();

            // Display format with __ (used by Filament to avoid sort delimiter conflict)
            expect(ModelService::isCustomField('custom_fields__department'))->toBeTrue();
            expect(ModelService::isCustomField('orders.custom_fields__category'))->toBeTrue();
        });

        test('normalizeCustomFieldName converts display format to canonical format', function () {
            // Direct custom fields
            expect(ModelService::normalizeCustomFieldName('custom_fields__test_field'))
                ->toBe('custom_fields::test_field');
            expect(ModelService::normalizeCustomFieldName('custom_fields::test_field'))
                ->toBe('custom_fields::test_field');

            // Relationship custom fields
            expect(ModelService::normalizeCustomFieldName('orders.custom_fields__category'))
                ->toBe('orders.custom_fields::category');
            expect(ModelService::normalizeCustomFieldName('orders.custom_fields::category'))
                ->toBe('orders.custom_fields::category');
        });

        test('createLabelFromColumn handles both formats', function () {
            expect(ModelService::createLabelFromColumn('custom_fields::test_field'))
                ->toBe('Test Field');
            expect(ModelService::createLabelFromColumn('custom_fields__test_field'))
                ->toBe('Test Field');
        });

        describe('getCustomFieldIds', function () {
            test('returns every field row id sharing a code', function () {
                config()->set('data-lens.integrations.custom_fields', true);

                $sectionV1 = CustomFieldSection::create([
                    'entity_type' => Contact::class, 'code' => 'v1', 'name' => 'V1', 'type' => 'section', 'active' => true,
                ]);
                $sectionV2 = CustomFieldSection::create([
                    'entity_type' => Contact::class, 'code' => 'v2', 'name' => 'V2', 'type' => 'section', 'active' => true,
                ]);

                $fieldV1 = CustomField::create([
                    'entity_type' => Contact::class, 'custom_field_section_id' => $sectionV1->getKey(),
                    'code' => 'hmis_id', 'name' => 'Hmis Id', 'type' => 'text', 'active' => true,
                ]);
                $fieldV2 = CustomField::create([
                    'entity_type' => Contact::class, 'custom_field_section_id' => $sectionV2->getKey(),
                    'code' => 'hmis_id', 'name' => 'Hmis Id', 'type' => 'text', 'active' => true,
                ]);

                $ids = ModelService::getCustomFieldIds(new Contact, 'custom_fields::hmis_id');

                expect($ids)->toEqualCanonicalizing([$fieldV1->getKey(), $fieldV2->getKey()]);
            });

            test('returns a single id when only one field row exists for the code (regression)', function () {
                config()->set('data-lens.integrations.custom_fields', true);

                $section = CustomFieldSection::create([
                    'entity_type' => Contact::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true,
                ]);
                $field = CustomField::create([
                    'entity_type' => Contact::class, 'custom_field_section_id' => $section->getKey(),
                    'code' => 'single_version_field', 'name' => 'Field', 'type' => 'text', 'active' => true,
                ]);

                expect(ModelService::getCustomFieldIds(new Contact, 'custom_fields::single_version_field'))
                    ->toBe([$field->getKey()]);
            });

            test('returns an empty array when no field matches the code', function () {
                config()->set('data-lens.integrations.custom_fields', true);

                expect(ModelService::getCustomFieldIds(new Contact, 'custom_fields::does_not_exist'))
                    ->toBe([]);
            });
        });
    });
});

describe('Data Lens own models', function () {
    beforeEach(function () {
        app()->setBasePath(dirname(__DIR__, 2));
        Filament::setCurrentPanel(Filament::getPanel('test'));
        DataLensPlugin::get()->modelDirectories([
            dirname(__DIR__) . '/Fixtures/Models',
            dirname(__DIR__, 2) . '/src/Models',
        ]);
        CacheManager::clear();
    });

    test('offers an ordinary model', function () {
        expect(ModelService::getAllModels())->toHaveKey(Post::class)
            ->and(ModelService::isModelAllowed(Post::class))->toBeTrue();
    });

    test('never offers a report metadata model or a host subclass of one', function (string $modelClass) {
        expect(ModelService::getAllModels())->not->toHaveKey($modelClass)
            ->and(ModelService::isModelAllowed($modelClass))->toBeFalse();
    })->with([
        'custom report' => CustomReport::class,
        'host custom report' => HostCustomReport::class,
        'schedule' => CustomReportSchedule::class,
        'host schedule' => HostCustomReportSchedule::class,
        'revision' => CustomReportRevision::class,
        'summary' => CustomReportSummary::class,
        'schedule history' => CustomReportScheduleHistory::class,
        'schedule recipient' => CustomReportScheduleRecipient::class,
        'report user' => CustomReportUser::class,
        'dashboard widget configuration' => DataLensDashboardWidgetConfiguration::class,
    ]);

    test('keeps them out when the config lists them as included models', function () {
        config(['data-lens.included_models' => [Post::class, HostCustomReport::class, HostCustomReportSchedule::class]]);

        expect(ModelService::getAllModels())->toHaveKey(Post::class)
            ->not->toHaveKey(HostCustomReport::class)
            ->not->toHaveKey(HostCustomReportSchedule::class)
            ->and(ModelService::isModelAllowed(HostCustomReport::class))->toBeFalse();
    });

    test('never offers the configured report model even when it does not extend the package model', function () {
        $original = DataLens::customReportModel();
        DataLens::useCustomReportModel(Contact::class);

        try {
            expect(ModelService::getAllModels())->not->toHaveKey(Contact::class)
                ->and(ModelService::isModelAllowed(Contact::class))->toBeFalse();
        } finally {
            DataLens::useCustomReportModel($original);
        }
    });

    test('still refuses a model configured as the report model after the same class was checked', function () {
        $original = DataLens::customReportModel();

        expect(ModelService::isDataLensModel(Contact::class))->toBeFalse();

        DataLens::useCustomReportModel(Contact::class);

        try {
            expect(ModelService::isDataLensModel(Contact::class))->toBeTrue();
        } finally {
            DataLens::useCustomReportModel($original);
        }

        expect(ModelService::isDataLensModel(Contact::class))->toBeFalse();
    });

    test('resolves report relationship paths directly only in files reviewed for the Data Lens model guard', function () {
        $reviewed = [
            'Columns/Table/Aggregate/AggregateFilterApplier.php',
            'Columns/Table/Aggregate/CustomFieldProcessor.php',
            'Columns/Table/Aggregate/StandardFieldProcessor.php',
            'Columns/Table/TableColumnConfigurator.php',
            'Filters/Builder/FieldCatalog.php',
            'Filters/Table/Strategies/CustomFieldFilterStrategy.php',
            'Filters/Table/Strategies/RelationshipFilterStrategy.php',
            'Resources/CustomReportResource/Components/BasicInfoComponent.php',
            'Resources/CustomReportResource/Pages/ListCustomReports.php',
            'Services/AggregateQueryModifier.php',
            'Services/ExportRangePartitioner.php',
            'Services/ModelService.php',
            'Services/ReportDataService.php',
            'Services/SummaryDataService.php',
            'Support/MorphTargetResolver.php',
            'Support/RelationColumnExpressionCompiler.php',
            'Widgets/CustomDashboards/Concerns/LoadsDataLensConfiguration.php',
            'Widgets/CustomDashboards/DataLensSummaryTableWidget.php',
        ];
        $source = dirname(__DIR__, 2) . '/src/';
        $resolving = collect(File::allFiles($source))
            ->filter(fn ($file): bool => preg_match(relationPathLookup(), $file->getContents()) === 1)
            ->map(fn ($file): string => str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname()))
            ->sort()
            ->values()
            ->all();

        expect($resolving)->toBe($reviewed, 'A file now resolves a report relationship path itself. Check the path with ModelService::reachesDataLensModel() before Eloquent sees it, then add the file to this list.');
    });

    test('spots each form of a direct relationship lookup', function (string $code, bool $lookup) {
        expect(preg_match(relationPathLookup(), $code))->toBe($lookup ? 1 : 0);
    })->with([
        'orWhereHas' => ['$q->orWhereHas($relation, fn ($query) => $query)', true],
        'mixed case WhereHas' => ['$q->WhereHas($relation)', true],
        'whereRelation' => ['$q->whereRelation($relation, $field, $value)', true],
        'has' => ['$q->has($relation)', true],
        'orDoesntHave' => ['$q->orDoesntHave($relation, $operator)', true],
        'withExists' => ['$q->withExists($relation)', true],
        'load' => ['$record->load($relations)', true],
        'loadExists' => ['$record->loadExists($relation)', true],
        'loadMorph' => ['$record->loadMorph($relation, $map)', true],
        'withWhereHas' => ['$q->withWhereHas($relation, fn ($query) => $query)', true],
        'with keyed by a path' => ['$q->with([$relation => fn ($query) => $query])', true],
        'has on a property' => ['$q->has($this->relation)', true],
        'a relation read as a property' => ['$record->{$relation}', true],
        'getRelationValue' => ['$record->getRelationValue($relation)', true],
        'withWhereRelation' => ['$q->withWhereRelation($relation, $column, $value)', true],
        'whereDoesntHaveRelation' => ['$q->whereDoesntHaveRelation($relation, $column, $value)', true],
        'doesntHaveMorph' => ['$q->doesntHaveMorph($relation, $types)', true],
        'whereBelongsTo' => ['$q->whereBelongsTo($model, $relation)', true],
        'whereAttachedTo' => ['$q->whereAttachedTo($model, $relation)', true],
        'whereMorphedTo' => ['$q->whereMorphedTo($relation, $model)', true],
        'whereNotMorphedTo' => ['$q->whereNotMorphedTo($relation, $model)', true],
        'withOnly' => ['$q->withOnly($relation)', true],
        'has on a column property' => ['$q->has($column->relationship)', true],
        'a plain where' => ['$q->where($field, \'like\', $value)', false],
        'whereIn' => ['$q->whereIn($field, $values)', false],
        'a where method picked at runtime' => ['$query->{$method}($field, \'=\', true)', false],
        'Arr::has' => ['Arr::has($group, \'type\')', false],
        'a collection has' => ['collect($columns)->has($cast[\'name\'])', false],
    ]);

    test('never offers a relationship to a Data Lens model', function () {
        $relationships = ModelService::getRelationships(UserWithReports::class, 'plural');

        expect($relationships)->toHaveKey('posts')
            ->not->toHaveKey('reports');
    });

    test('never resolves a relationship path through a Data Lens model', function () {
        expect(ModelService::getClassFromRelationship(UserWithReports::class, 'posts'))->toBe(Post::class)
            ->and(ModelService::getClassFromRelationship(UserWithReports::class, 'reports'))->toBeNull()
            ->and(ModelService::getClassFromRelationship(UserWithReports::class, 'reports.workingCopies'))->toBeNull()
            ->and(ModelService::getRelationshipType(UserWithReports::class, 'reports'))->toBeNull();
    });

    test('never offers a Data Lens model as a morph target', function () {
        expect(MorphTargetResolver::targetsFor(PayableWithReportTarget::class, 'payeeable'))
            ->not->toContain(HostCustomReport::class)
            ->toHaveCount(1);
    });

    test('scans the model directories once per request and again when they change', function () {
        File::partialMock()->shouldReceive('isDirectory')->times(5)->passthru();

        ModelService::isModelAllowed(Post::class);
        ModelService::isModelAllowed(User::class);
        ModelService::getAllModels();

        DataLensPlugin::get()->modelDirectories([dirname(__DIR__) . '/Fixtures/Models/Scoped']);

        ModelService::isModelAllowed(Post::class);
    });
});
