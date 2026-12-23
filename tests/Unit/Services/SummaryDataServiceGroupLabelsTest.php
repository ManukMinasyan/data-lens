<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;

function summaryGroupsOfContacts(string $processingPath, array $groupFields, ?string $groupBy = null): array
{
    $service = app(SummaryDataService::class);

    $config = [
        'grouping' => ['columns' => array_map(
            fn (string $field): array => ['field_name' => $field, 'group_by' => $groupBy],
            $groupFields,
        )],
        'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
    ];

    return (new ReflectionMethod($service, $processingPath))
        ->invoke($service, Contact::query()->orderBy('id'), $config)
        ->all();
}

dataset('summary processing paths', [
    'regular collections' => ['processWithRegularCollections'],
    'lazy collections' => ['processWithLazyCollections'],
]);

it('keeps a group label that contains a pipe', function (string $processingPath): void {
    Contact::create(['name' => 'North|East']);
    Contact::create(['name' => 'North|East']);
    Contact::create(['name' => 'South']);

    expect(summaryGroupsOfContacts($processingPath, ['name']))->toBe([
        ['name' => 'North|East', 'total' => 2],
        ['name' => 'South', 'total' => 1],
    ]);
})->with('summary processing paths');

it('keeps the text group_ inside a group label', function (string $processingPath): void {
    Contact::create(['name' => 'support_group_a']);

    expect(summaryGroupsOfContacts($processingPath, ['name']))->toBe([
        ['name' => 'support_group_a', 'total' => 1],
    ]);
})->with('summary processing paths');

it('keeps two group columns apart when a value contains a pipe', function (string $processingPath): void {
    Contact::create(['name' => 'a|b', 'phone' => 'c']);
    Contact::create(['name' => 'a', 'phone' => 'b|c']);

    expect(summaryGroupsOfContacts($processingPath, ['name', 'phone']))->toBe([
        ['name' => 'a|b', 'phone' => 'c', 'total' => 1],
        ['name' => 'a', 'phone' => 'b|c', 'total' => 1],
    ]);
})->with('summary processing paths');

it('reads the group values of each record once', function (string $processingPath): void {
    Exceptions::fake();

    Contact::create(['name' => 'Alpha team']);
    Contact::create(['name' => 'Alpha team']);
    Contact::create(['name' => 'Beta team']);

    summaryGroupsOfContacts($processingPath, ['name'], groupBy: 'month');

    Exceptions::assertReportedCount(3);
})->with('summary processing paths');
