<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;

class CustomReportSummaryFactory extends Factory
{
    protected $model = CustomReportSummary::class;

    public function definition(): array
    {
        return [
            'custom_report_id' => CustomReport::factory(),
            'name' => $this->faker->words(2, true) . ' Summary',
            'configuration' => [
                'grouping' => [
                    'columns' => [
                        [
                            'field_name' => 'created_at',
                            'group_by' => 'month',
                        ],
                    ],
                ],
                'aggregations' => [
                    [
                        'source_column' => 'id',
                        'function' => 'count',
                        'label' => 'Total Count',
                    ],
                ],
            ],
            'processing_strategy' => 'auto',
            'cache_enabled' => true,
            'cached_at' => null,
            'cached_data' => null,
            'widget_configurations' => [],
        ];
    }

    public function withBasicWidgets(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'widget_configurations' => [
                    [
                        'id' => $this->faker->uuid,
                        'title' => 'Stats Overview Widget',
                        'type' => 'stats_overview',
                        'placement' => 'report_header',
                        'configuration' => [
                            'columnSpan' => '2',
                        ],
                        'styling' => [],
                        'sort_order' => 0,
                        'is_active' => true,
                    ],
                    [
                        'id' => $this->faker->uuid,
                        'title' => 'Chart Widget',
                        'type' => 'chart',
                        'placement' => 'report_footer',
                        'configuration' => [
                            'columnSpan' => '12',
                            'chartType' => 'bar',
                            'xAxisField' => 'created_at',
                            'xAxisType' => 'time',
                            'yAxisField' => 'count',
                            'yAxisType' => 'linear',
                            'xAxisLabel' => 'Date',
                            'yAxisLabel' => 'Count',
                        ],
                        'styling' => [],
                        'sort_order' => 1,
                        'is_active' => true,
                    ],
                ],
            ];
        });
    }

    public function withGroupingByStatus(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'configuration' => [
                    'grouping' => [
                        'columns' => [
                            [
                                'field_name' => 'status',
                                'group_by' => null,
                            ],
                        ],
                    ],
                    'aggregations' => [
                        [
                            'source_column' => 'id',
                            'function' => 'count',
                            'label' => 'Count by Status',
                        ],
                    ],
                ],
            ];
        });
    }

    public function withMultipleAggregations(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'configuration' => [
                    'grouping' => [
                        'columns' => [
                            [
                                'field_name' => 'created_at',
                                'group_by' => 'month',
                            ],
                        ],
                    ],
                    'aggregations' => [
                        [
                            'source_column' => 'id',
                            'function' => 'count',
                            'label' => 'Total Records',
                        ],
                        [
                            'source_column' => 'amount',
                            'function' => 'sum',
                            'label' => 'Total Amount',
                        ],
                        [
                            'source_column' => 'amount',
                            'function' => 'avg',
                            'label' => 'Average Amount',
                        ],
                    ],
                ],
            ];
        });
    }

    public function cached(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'cache_enabled' => true,
                'cached_at' => now(),
                'cached_data' => [
                    'summary' => [
                        ['group' => '2025-01', 'count' => 10, 'total' => 1000],
                        ['group' => '2025-02', 'count' => 15, 'total' => 1500],
                    ],
                    'generated_at' => now()->toIso8601String(),
                ],
            ];
        });
    }
}
