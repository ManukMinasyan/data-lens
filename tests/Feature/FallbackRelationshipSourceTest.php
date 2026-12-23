<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\User;

function relationFallbackReport(string $model, array $sources): CustomReport
{
    return CustomReport::factory()->create([
        'data_model' => $model,
        'columns' => [[
            'field' => 'fb_rel',
            'label' => 'Best Available',
            'type' => ColumnType::TEXT->value,
            'classification' => ColumnClassification::FALLBACK->value,
            'fallback' => ['sources' => $sources, 'treat_blank_as_missing' => true],
        ]],
    ]);
}

function resolvedFallback(CustomReport $report): mixed
{
    return app(ReportDataService::class)->buildQuery($report)->first()->fallback_fb_rel;
}

it('reads a column across a belongs-to relationship', function (): void {
    $user = User::factory()->create(['name' => 'Owner Name']);
    Contact::create(['name' => 'Kid', 'phone' => null, 'user_id' => $user->getKey()]);

    $report = relationFallbackReport(Contact::class, [
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'name', 'relationship' => 'user'],
    ]);

    expect(resolvedFallback($report))->toBe('Owner Name');
});

it('prefers an earlier base column over a later relationship column', function (): void {
    $user = User::factory()->create(['name' => 'Owner Name']);
    Contact::create(['name' => 'Kid', 'phone' => '555-OWN', 'user_id' => $user->getKey()]);

    $report = relationFallbackReport(Contact::class, [
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'name', 'relationship' => 'user'],
    ]);

    expect(resolvedFallback($report))->toBe('555-OWN');
});

it('falls past a relationship column when the related row is missing', function (): void {
    Contact::create(['name' => 'Orphan', 'phone' => null, 'user_id' => null]);

    $report = relationFallbackReport(Contact::class, [
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'name', 'relationship' => 'user'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(resolvedFallback($report))->toBe('None');
});

it('treats a blank relationship value as missing', function (): void {
    $user = User::factory()->create(['name' => '   ']);
    Contact::create(['name' => 'Blank Owner', 'phone' => null, 'user_id' => $user->getKey()]);

    $report = relationFallbackReport(Contact::class, [
        ['type' => 'column', 'field' => 'name', 'relationship' => 'user'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(resolvedFallback($report))->toBe('None');
});

it('walks a nested to-one path', function (): void {
    $user = User::factory()->create(['name' => 'Grandparent Owner']);
    $parent = Contact::create(['name' => 'Parent', 'user_id' => $user->getKey()]);
    Contact::create(['name' => 'Child', 'phone' => null, 'parent_id' => $parent->getKey()]);

    $report = relationFallbackReport(Contact::class, [
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'name', 'relationship' => 'parent.user'],
    ]);

    $rows = app(ReportDataService::class)->buildQuery($report)->orderBy('id')->get();

    expect($rows->last()->fallback_fb_rel)->toBe('Grandparent Owner');
});

it('aliases a self referential hop so the correlation is unambiguous', function (): void {
    $parent = Contact::create(['name' => 'Parent Name']);
    Contact::create(['name' => 'Child', 'phone' => null, 'parent_id' => $parent->getKey()]);

    $compiled = RelationColumnExpressionCompiler::compile(new Contact, 'parent', 'name');

    expect($compiled)->not->toBeNull()
        ->and($compiled->sql)->toContain('dl_fb_0');

    $report = relationFallbackReport(Contact::class, [
        ['type' => 'column', 'field' => 'phone'],
        ['type' => 'column', 'field' => 'name', 'relationship' => 'parent'],
    ]);

    $rows = app(ReportDataService::class)->buildQuery($report)->orderBy('id')->get();

    expect($rows->last()->fallback_fb_rel)->toBe('Parent Name');
});

it('resolves a column on the declared morph branch', function (): void {
    $target = PayableTargetA::create(['name' => 'Branch A Name']);
    Payable::create(['amount' => 10, 'payeeable_type' => PayableTargetA::class, 'payeeable_id' => $target->getKey()]);

    $encoded = RelationshipPathSegment::encodeSegment('payeeable', PayableTargetA::class);

    $report = relationFallbackReport(Payable::class, [
        ['type' => 'column', 'field' => 'name', 'relationship' => $encoded],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(resolvedFallback($report))->toBe('Branch A Name');
});

it('refuses a morph path with no declared branch', function (): void {
    expect(RelationColumnExpressionCompiler::compile(new Payable, 'payeeable', 'name'))->toBeNull();
});

// "The first of many" is not a value the report author asked for, so a to-many
// hop is refused rather than resolved with an arbitrary limit 1.
it('refuses a to-many relationship', function (): void {
    expect(RelationColumnExpressionCompiler::compile(new User, 'contacts', 'name'))->toBeNull();
});

it('binds nothing it does not need and produces executable sql', function (): void {
    $compiled = RelationColumnExpressionCompiler::compile(new Contact, 'user', 'name');

    expect($compiled->sql)->toStartWith('(select')
        ->and($compiled->sql)->toContain('limit 1');

    Contact::create(['name' => 'Exec']);

    $report = relationFallbackReport(Contact::class, [
        ['type' => 'column', 'field' => 'name', 'relationship' => 'user'],
        ['type' => 'literal', 'literal' => 'None'],
    ]);

    expect(fn () => app(ReportDataService::class)->buildQuery($report)->get())->not->toThrow(Exception::class);
});
