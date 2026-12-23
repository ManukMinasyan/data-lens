<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Database\Factories;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;

class CustomReportScheduleFactory extends Factory
{
    protected $model = CustomReportSchedule::class;

    public function definition(): array
    {
        return [
            'custom_report_id' => CustomReport::factory(),
            'name' => $this->faker->words(2, true) . ' Schedule',
            'status' => ScheduleStatus::ACTIVE,
            'runs_count' => 0,
            'start_date' => Carbon::today(),
            'end_date' => null,
            'time' => '09:00',
            'timezone' => 'UTC',
            'export_format' => 'csv',
            'email_subject' => 'Your Scheduled Report',
            'email_body' => 'Please find your scheduled report attached.',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
            'settings' => json_encode(['format' => 'csv']),
            'creator_id' => null,
        ];
    }

    public function daily(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'rrule' => 'FREQ=DAILY;INTERVAL=1',
            ];
        });
    }

    public function weekly(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'rrule' => 'FREQ=WEEKLY;INTERVAL=1;BYDAY=MO',
            ];
        });
    }

    public function monthly(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'rrule' => 'FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=1',
            ];
        });
    }

    public function withTimezone(string $timezone): static
    {
        return $this->state(function (array $attributes) use ($timezone) {
            return [
                'timezone' => $timezone,
            ];
        });
    }

    public function withTime(string $time): static
    {
        return $this->state(function (array $attributes) use ($time) {
            return [
                'time' => $time,
            ];
        });
    }

    public function withEndDate(Carbon $endDate): static
    {
        return $this->state(function (array $attributes) use ($endDate) {
            return [
                'end_date' => $endDate->toDateString(),
            ];
        });
    }

    public function inactive(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'status' => ScheduleStatus::PAUSED,
            ];
        });
    }

    public function completed(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'status' => ScheduleStatus::COMPLETED,
            ];
        });
    }
}
