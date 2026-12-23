<?php

use Padmission\DataLens\DataLensPlugin;

function packageExcludedColumns(): array
{
    return (require __DIR__ . '/../../config/data-lens.php')['excluded_columns']['global'];
}

test('plugin returns base config when no overrides are set', function () {
    config()->set('data-lens.excluded_models', ['App\\Models\\Tenant']);
    config()->set('data-lens.included_models', []);
    config()->set('data-lens.included_relationships', []);
    config()->set('data-lens.excluded_relationships', ['tenant']);
    config()->set('data-lens.included_columns', ['global' => [], 'models' => []]);
    config()->set('data-lens.excluded_columns', ['global' => ['tenant_id'], 'models' => []]);

    $plugin = DataLensPlugin::make();

    expect($plugin->getExcludedModels())->toBe(['App\\Models\\Tenant']);
    expect($plugin->getIncludedModels())->toBe([]);
    expect($plugin->getExcludedRelationships())->toBe(['tenant']);
    expect($plugin->getIncludedRelationships())->toBe([]);
    expect($plugin->getExcludedColumns())->toBe(['global' => ['tenant_id', ...packageExcludedColumns()], 'models' => []]);
    expect($plugin->getIncludedColumns())->toBe(['global' => [], 'models' => []]);
});

test('includeModel removes the model from the base excluded list', function () {
    config()->set('data-lens.excluded_models', ['App\\Models\\Tenant', 'App\\Models\\Secret']);
    config()->set('data-lens.included_models', []);

    $plugin = DataLensPlugin::make()->includeModel('App\\Models\\Tenant');

    expect($plugin->getExcludedModels())->toBe(['App\\Models\\Secret']);
});

test('includeModels accepts an array', function () {
    config()->set('data-lens.excluded_models', ['App\\Models\\Tenant', 'App\\Models\\Secret']);

    $plugin = DataLensPlugin::make()->includeModels(['App\\Models\\Tenant', 'App\\Models\\Secret']);

    expect($plugin->getExcludedModels())->toBe([]);
});

test('excludeModel adds the model to the base excluded list', function () {
    config()->set('data-lens.excluded_models', ['App\\Models\\Tenant']);

    $plugin = DataLensPlugin::make()->excludeModel('App\\Models\\Audit');

    expect($plugin->getExcludedModels())->toEqualCanonicalizing(['App\\Models\\Tenant', 'App\\Models\\Audit']);
});

test('includeModel adds to the allowlist when one is configured', function () {
    config()->set('data-lens.included_models', ['App\\Models\\User']);
    config()->set('data-lens.excluded_models', []);

    $plugin = DataLensPlugin::make()->includeModel('App\\Models\\Tenant');

    expect($plugin->getIncludedModels())->toEqualCanonicalizing(['App\\Models\\User', 'App\\Models\\Tenant']);
});

test('includeModel without a base allowlist leaves the allowlist empty', function () {
    config()->set('data-lens.included_models', []);
    config()->set('data-lens.excluded_models', ['App\\Models\\Tenant']);

    $plugin = DataLensPlugin::make()->includeModel('App\\Models\\Tenant');

    // Empty allowlist means "no restriction" — adding a single include should not
    // collapse that into a one-model allowlist that would hide every other model.
    expect($plugin->getIncludedModels())->toBe([]);
    expect($plugin->getExcludedModels())->toBe([]);
});

test('includeRelationship removes a relationship from the base excluded list', function () {
    config()->set('data-lens.excluded_relationships', ['tenant', 'audits']);

    $plugin = DataLensPlugin::make()->includeRelationship('tenant');

    expect($plugin->getExcludedRelationships())->toBe(['audits']);
});

test('excludeRelationships accepts an array', function () {
    config()->set('data-lens.excluded_relationships', []);

    $plugin = DataLensPlugin::make()->excludeRelationships(['audits', 'logs']);

    expect($plugin->getExcludedRelationships())->toBe(['audits', 'logs']);
});

test('includeColumn defaults to the global list', function () {
    config()->set('data-lens.excluded_columns', ['global' => ['tenant_id'], 'models' => []]);

    $plugin = DataLensPlugin::make()->includeColumn('tenant_id');

    expect($plugin->getExcludedColumns())->toBe(['global' => packageExcludedColumns(), 'models' => []]);
});

test('a published excluded_columns list keeps the package secret column defaults', function () {
    config()->set('data-lens.excluded_columns', [
        'global' => ['password', 'remember_token', 'two_factor_secret', 'api_token', 'deleted_at', 'tenant_id'],
        'models' => [],
    ]);

    $excluded = DataLensPlugin::make()->getExcludedColumns()['global'];

    expect($excluded)->toContain('deleted_at', 'tenant_id', ...packageExcludedColumns());
});

test('includeColumn can allow a package secret column default back', function () {
    config()->set('data-lens.excluded_columns', ['global' => ['tenant_id'], 'models' => []]);

    $excluded = DataLensPlugin::make()->includeColumn('api_key')->getExcludedColumns()['global'];

    expect($excluded)->not->toContain('api_key')
        ->and($excluded)->toContain('tenant_id', 'access_token');
});

test('includeColumn targets a specific model when provided', function () {
    config()->set('data-lens.excluded_columns', [
        'global' => [],
        'models' => [
            'App\\Models\\User' => ['tenant_id'],
        ],
    ]);

    $plugin = DataLensPlugin::make()->includeColumn('tenant_id', 'App\\Models\\User');

    expect($plugin->getExcludedColumns()['models']['App\\Models\\User'])->toBe([]);
});

test('excludeColumn adds to the global list', function () {
    config()->set('data-lens.excluded_columns', ['global' => [], 'models' => []]);

    $plugin = DataLensPlugin::make()->excludeColumn('salary');

    expect($plugin->getExcludedColumns()['global'])->toBe([...packageExcludedColumns(), 'salary']);
});

test('excludeColumn can target a specific model', function () {
    config()->set('data-lens.excluded_columns', ['global' => [], 'models' => []]);

    $plugin = DataLensPlugin::make()->excludeColumn('email', 'App\\Models\\User');

    expect($plugin->getExcludedColumns()['models']['App\\Models\\User'])->toBe(['email']);
});

test('plugin configuration is isolated per instance', function () {
    config()->set('data-lens.excluded_models', ['App\\Models\\Tenant']);

    $appPlugin = DataLensPlugin::make();
    $adminPlugin = DataLensPlugin::make()->includeModel('App\\Models\\Tenant');

    expect($appPlugin->getExcludedModels())->toBe(['App\\Models\\Tenant']);
    expect($adminPlugin->getExcludedModels())->toBe([]);
});

test('hasModelsAllowlist reports whether an allowlist is configured even when plugin empties it', function () {
    config()->set('data-lens.included_models', ['App\\Models\\User']);
    config()->set('data-lens.excluded_models', []);

    $plugin = DataLensPlugin::make()->excludeModel('App\\Models\\User');

    // The merged allowlist is empty after the plugin exclusion, but the
    // allowlist mode itself must still be reported as configured so that
    // ModelService keeps enforcing it instead of broadening access.
    expect($plugin->getIncludedModels())->toBe([]);
    expect($plugin->hasModelsAllowlist())->toBeTrue();
});

test('hasModelsAllowlist is false when no allowlist is configured', function () {
    config()->set('data-lens.included_models', []);

    expect(DataLensPlugin::make()->hasModelsAllowlist())->toBeFalse();
});

test('hasRelationshipsAllowlist reports whether an allowlist is configured even when plugin empties it', function () {
    config()->set('data-lens.included_relationships', ['tenant']);
    config()->set('data-lens.excluded_relationships', []);

    $plugin = DataLensPlugin::make()->excludeRelationship('tenant');

    expect($plugin->getIncludedRelationships())->toBe([]);
    expect($plugin->hasRelationshipsAllowlist())->toBeTrue();
});

test('hasGlobalColumnsAllowlist is true when a global allowlist is configured', function () {
    config()->set('data-lens.included_columns', ['global' => ['id', 'name'], 'models' => []]);

    expect(DataLensPlugin::make()->hasGlobalColumnsAllowlist())->toBeTrue();
});

test('hasGlobalColumnsAllowlist is false when no global allowlist is configured', function () {
    config()->set('data-lens.included_columns', ['global' => [], 'models' => []]);

    expect(DataLensPlugin::make()->hasGlobalColumnsAllowlist())->toBeFalse();
});

test('hasModelColumnsAllowlist reflects per-model allowlist configuration', function () {
    config()->set('data-lens.included_columns', [
        'global' => [],
        'models' => [
            'App\\Models\\User' => ['id', 'name'],
        ],
    ]);

    $plugin = DataLensPlugin::make();

    expect($plugin->hasModelColumnsAllowlist('App\\Models\\User'))->toBeTrue();
    expect($plugin->hasModelColumnsAllowlist('App\\Models\\Order'))->toBeFalse();
});
