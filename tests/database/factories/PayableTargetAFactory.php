<?php

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;

class PayableTargetAFactory extends Factory
{
    protected $model = PayableTargetA::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'email' => fake()->companyEmail(),
        ];
    }
}
