<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Membership;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Membership>
 */
class MembershipFactory extends Factory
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
            'aidant_adhesion_form_id' => null,
            'payment_id' => null,
            'amount_paid_cents' => 0,
            'activated_at' => now(),
        ];
    }

    public function forYear(int $year): static
    {
        return $this->state(fn (array $attributes) => [
            'year' => $year,
            'activated_at' => now()->setDate($year, 6, 1),
        ]);
    }
}
