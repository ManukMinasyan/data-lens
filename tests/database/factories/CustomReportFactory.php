<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

class CustomReportFactory extends Factory
{
    protected $model = CustomReport::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->words(3, true) . ' Report',
            'api_uuid' => $this->faker->uuid,
            'data_model' => User::class,
            'columns' => [],
            'filters' => [],
            'settings' => ['filters' => [], 'api' => ['enabled' => false]],
            'creator_id' => null,
        ];
    }

    public function simple(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'columns' => json_encode([]),
                'filters' => json_encode([]),
                'settings' => json_encode(['filters' => [], 'api' => ['enabled' => false]]),
            ];
        });
    }

    public function draft(): static
    {
        return $this->state(fn (): array => ['is_draft' => true]);
    }

    public function workingCopyOf(CustomReport $original): static
    {
        return $this->state(fn (): array => [
            'is_draft' => true,
            'draft_of_id' => $original->getKey(),
        ]);
    }

    public function createSimple(array $attributes = []): CustomReport
    {
        $data = array_merge($this->getRawAttributes(null), $attributes);

        // Use Eloquent create method which is database-agnostic
        // This properly handles auto-incrementing IDs across different databases
        $report = CustomReport::create([
            'name' => $data['name'],
            'api_uuid' => $data['api_uuid'] ?? $this->faker->uuid,
            'data_model' => $data['data_model'],
            'columns' => $data['columns'] ?? [],
            'filters' => $data['filters'] ?? [],
            'settings' => $data['settings'] ?? ['filters' => [], 'api' => ['enabled' => false]],
            'creator_id' => $data['creator_id'],
            'is_draft' => $data['is_draft'] ?? false,
            'draft_of_id' => $data['draft_of_id'] ?? null,
        ]);

        return $report;
    }
}
