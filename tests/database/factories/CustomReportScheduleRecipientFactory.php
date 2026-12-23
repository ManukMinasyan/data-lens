<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;

class CustomReportScheduleRecipientFactory extends Factory
{
    protected $model = CustomReportScheduleRecipient::class;

    public function definition(): array
    {
        return [
            'report_schedule_id' => CustomReportSchedule::factory(),
            'email' => $this->faker->safeEmail(),
            'name' => $this->faker->name(),
        ];
    }
}
