<?php

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;

class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
        ];
    }
}
