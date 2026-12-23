<?php

use Padmission\DataLens\Filters\TableRepeater\DataTransformer;

it('strips out empty filter groups from database transformation', function () {
    $data = [
        [
            'type' => 'filter_group',
        ],
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'email',
                            'operator' => 'contains',
                            'value' => 'example.com',
                        ],
                    ],
                ],
                'logic_operator' => 'and',
            ],
        ],
    ];

    $result = DataTransformer::transformForDatabase($data);

    expect($result)
        ->toHaveCount(1)
        ->and($result[0]['data']['expressions'])
        ->toHaveCount(1)
        ->and($result[0]['data']['expressions'][0]['data']['field'])
        ->toBe('email');
});

it('strips filter groups with empty expressions array', function () {
    $data = [
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [],
                'logic_operator' => 'and',
            ],
        ],
    ];

    expect(DataTransformer::transformForDatabase($data))->toHaveCount(0);
});

it('strips filter groups missing the data key entirely', function () {
    $data = [
        [
            'type' => 'filter_group',
        ],
    ];

    expect(DataTransformer::transformForDatabase($data))->toHaveCount(0);
});

it('preserves valid filter groups with expressions', function () {
    $data = [
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'name',
                            'operator' => 'equals',
                            'value' => 'John',
                        ],
                    ],
                ],
                'logic_operator' => 'and',
            ],
        ],
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [
                    [
                        'type' => 'relationship_expression',
                        'data' => [
                            'relationship' => 'company',
                            'fields' => [],
                        ],
                    ],
                ],
                'logic_operator' => 'or',
            ],
        ],
    ];

    expect(DataTransformer::transformForDatabase($data))->toHaveCount(2);
});

it('returns empty array for null and empty inputs', function () {
    expect(DataTransformer::transformForDatabase(null))
        ->toBe([])
        ->and(DataTransformer::transformForDatabase([]))
        ->toBe([]);
});

it('re-indexes array keys after filtering', function () {
    $data = [
        [
            'type' => 'filter_group',
        ],
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => ['field' => 'name', 'operator' => 'equals', 'value' => 'Test'],
                    ],
                ],
                'logic_operator' => 'and',
            ],
        ],
        [
            'type' => 'filter_group',
            'data' => [
                'expressions' => [],
                'logic_operator' => 'or',
            ],
        ],
    ];

    $result = DataTransformer::transformForDatabase($data);

    expect($result)
        ->toHaveCount(1)
        ->and(array_keys($result))
        ->toBe([0]);
});

it('hydrates in-operator values onto value_array and select_value for form reopen', function () {
    $stored = [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'status',
                            'operator' => 'in',
                            'value' => ['paid', 'pending'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = DataTransformer::transformForForm($stored);
    $expression = $result[0]['data']['expressions'][0]['data'];

    expect($expression['value_array'])->toBe(['paid', 'pending'])
        ->and($expression['select_value'])->toBe(['paid', 'pending'])
        ->and($expression['value'])->toBeNull();
});

it('hydrates not_in values from already-split value_array', function () {
    $stored = [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'status',
                            'operator' => 'not_in',
                            'value' => null,
                            'value_array' => ['cancelled'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = DataTransformer::transformForForm($stored);
    $expression = $result[0]['data']['expressions'][0]['data'];

    expect($expression['value_array'])->toBe(['cancelled'])
        ->and($expression['select_value'])->toBe(['cancelled'])
        ->and($expression['value'])->toBeNull();
});

it('merges in-operator value_array back into value for database storage', function () {
    $form = [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'status',
                            'operator' => 'in',
                            'value' => null,
                            'value_array' => ['paid'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = DataTransformer::transformForDatabase($form);
    $expression = $result[0]['data']['expressions'][0]['data'];

    expect($expression['value'])->toBe(['paid'])
        ->and($expression)->not->toHaveKey('value_array');
});

it('round-trips in-operator values through form hydration and database storage', function () {
    $stored = [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'status',
                            'operator' => 'in',
                            'value' => ['paid'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $forForm = DataTransformer::transformForForm($stored);
    $forDatabase = DataTransformer::transformForDatabase($forForm);

    expect($forDatabase[0]['data']['expressions'][0]['data']['value'])->toBe(['paid']);
});

it('merges nested relationship in-operator value_array back into value', function () {
    $form = [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'relationship_expression',
                        'data' => [
                            'relationship' => 'orders',
                            'condition_type' => 'has',
                            'fields' => [
                                [
                                    'type' => 'field_expression',
                                    'data' => [
                                        'field' => 'status',
                                        'operator' => 'in',
                                        'value' => null,
                                        'value_array' => ['paid'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = DataTransformer::transformForDatabase($form);
    $nested = $result[0]['data']['expressions'][0]['data']['fields'][0]['data'];

    expect($nested['value'])->toBe(['paid'])
        ->and($nested)->not->toHaveKey('value_array');
});

it('round-trips nested relationship in-operator values through form hydration and database storage', function () {
    $stored = [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'relationship_expression',
                        'data' => [
                            'relationship' => 'orders',
                            'condition_type' => 'has',
                            'fields' => [
                                [
                                    'type' => 'field_expression',
                                    'data' => [
                                        'field' => 'status',
                                        'operator' => 'in',
                                        'value' => ['paid', 'pending'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $forForm = DataTransformer::transformForForm($stored);
    $hydrated = $forForm[0]['data']['expressions'][0]['data']['fields'][0]['data'];

    expect($hydrated['value_array'])->toBe(['paid', 'pending'])
        ->and($hydrated['select_value'])->toBe(['paid', 'pending'])
        ->and($hydrated['value'])->toBeNull();

    $forDatabase = DataTransformer::transformForDatabase($forForm);
    $nested = $forDatabase[0]['data']['expressions'][0]['data']['fields'][0]['data'];

    expect($nested['value'])->toBe(['paid', 'pending'])
        ->and($nested)->not->toHaveKey('value_array');
});

it('hydrates a scalar equals value onto select_value without splitting', function () {
    $stored = [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => [
                            'field' => 'status',
                            'operator' => 'equals',
                            'value' => 'paid',
                        ],
                    ],
                ],
            ],
        ],
    ];

    $result = DataTransformer::transformForForm($stored);
    $expression = $result[0]['data']['expressions'][0]['data'];

    expect($expression['select_value'])->toBe('paid')
        ->and($expression['value'])->toBe('paid')
        ->and($expression)->not->toHaveKey('value_array');
});
