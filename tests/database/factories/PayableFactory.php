<?php

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;

class PayableFactory extends Factory
{
    protected $model = Payable::class;

    public function definition(): array
    {
        return [
            'amount' => fake()->randomFloat(2, 1, 1000),
        ];
    }
}
