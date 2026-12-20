<?php

namespace Database\Factories;

use App\Models\Policy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Policy>
 */
class PolicyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'slug' => 'privacy',
            'heading' => 'Privacy Policy',
            'description' => $this->faker->sentence(),
            'content' => '<h3>1. Introduction</h3><p>'.$this->faker->paragraph().'</p>',
        ];
    }
}
