<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * The current model being used by the factory.
     */
    protected $model = Product::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sku' => fake()->unique()->bothify('PROD-####'),
            'name' => fake()->word(),
            'description' => fake()->sentence(),
            'unit_price' => fake()->randomFloat(2, 1, 1000),
            'is_active' => true,
        ];
    }
}
