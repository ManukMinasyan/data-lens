<?php

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;

class PayableTargetBFactory extends Factory
{
    protected $model = PayableTargetB::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'website' => fake()->url(),
        ];
    }
}
