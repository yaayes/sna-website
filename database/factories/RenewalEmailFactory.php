<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\RenewalEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RenewalEmail>
 */
class RenewalEmailFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'year' => (int) now()->year,
            'is_reminder' => false,
        ];
    }
}
