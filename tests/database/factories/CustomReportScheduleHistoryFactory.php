<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;

class CustomReportScheduleHistoryFactory extends Factory
{
    protected $model = CustomReportScheduleHistory::class;

    public function definition(): array
    {
        return [
            'report_schedule_id' => CustomReportSchedule::factory(),
            'status' => ScheduleHistoryStatus::SUCCESS,
            'executed_at' => now(),
            'completed_at' => now(),
            'recipient_count' => $this->faker->numberBetween(1, 10),
            'file_size' => $this->faker->numberBetween(1024, 1048576), // 1KB to 1MB
            'processing_time' => $this->faker->numberBetween(100, 5000), // 100ms to 5s
            'email_sent' => true,
            'error_message' => null,
        ];
    }

    public function pending(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'status' => ScheduleHistoryStatus::PENDING,
                'completed_at' => null,
                'file_size' => null,
                'processing_time' => null,
                'email_sent' => false,
            ];
        });
    }

    public function processing(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'status' => ScheduleHistoryStatus::PROCESSING,
                'completed_at' => null,
                'file_size' => null,
                'processing_time' => null,
                'email_sent' => false,
            ];
        });
    }

    public function failed(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'status' => ScheduleHistoryStatus::FAILED,
                'error_message' => $this->faker->sentence(),
                'file_size' => null,
                'email_sent' => false,
            ];
        });
    }
}
