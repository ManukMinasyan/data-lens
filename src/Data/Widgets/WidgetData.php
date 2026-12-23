<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Widgets;

use Padmission\DataLens\Enums\WidgetType;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class WidgetData extends Data
{
    public function __construct(
        #[Required]
        public string $id,
        #[Required]
        public string $title,
        #[Required]
        public WidgetType $type,
        #[Required]
        public string $placement,
        public WidgetConfigurationData $configuration,
        public WidgetStylingData $styling,
        public int $sortOrder = 0,
        public bool $isActive = true,
    ) {}

    public static function fromArray(array $data): self
    {
        // Extract custom colors with aggregation IDs and merge into styling
        $stylingData = $data['styling'] ?? [];

        // Process custom_colors_with_labels to create ID-to-color mapping
        if (! empty($data['custom_colors_with_labels'])) {
            $colorMap = [];

            foreach ($data['custom_colors_with_labels'] as $item) {
                if (! empty($item['color']) && ! empty($item['data_series_id'])) {
                    $colorMap[$item['data_series_id']] = $item['color'];
                }
            }

            $stylingData['colorMap'] = $colorMap;
        }

        // Prepare configuration data with stat widget settings
        $configData = $data['configuration'] ?? [];

        // Include custom_options from the form data into configuration
        if (! empty($data['custom_options'])) {
            $configData['custom_options'] = $data['custom_options'];
        }

        return new self(
            id: $data['id'] ?? uniqid('widget_'),
            title: $data['title'] ?? '',
            type: WidgetType::from($data['type'] ?? 'stats_overview'),
            placement: $data['placement'] ?? 'report_header',
            configuration: WidgetConfigurationData::from($configData),
            styling: WidgetStylingData::from($stylingData),
            sortOrder: $data['sort_order'] ?? 0,
            isActive: $data['is_active'] ?? true,
        );
    }
}
