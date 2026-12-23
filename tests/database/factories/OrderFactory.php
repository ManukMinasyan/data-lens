<?php

namespace Padmission\DataLens\Tests\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'total' => $this->faker->randomFloat(2, 10, 1000),
            'status' => $this->faker->randomElement(['pending', 'processing', 'completed', 'cancelled']),
            'tenant_id' => null,
            'shipped_at' => null,
            'delivered_at' => null,
        ];
    }

    public function shipped(): static
    {
        return $this->state(fn (array $attributes): array => [
            'shipped_at' => $this->faker->dateTimeBetween('-30 days', '-1 day'),
        ]);
    }

    public function delivered(): static
    {
        return $this->state(function (array $attributes): array {
            $shippedAt = $attributes['shipped_at'] ?? $this->faker->dateTimeBetween('-30 days', '-7 days');

            return [
                'shipped_at' => $shippedAt,
                'delivered_at' => $this->faker->dateTimeBetween($shippedAt, 'now'),
            ];
        });
    }
}
