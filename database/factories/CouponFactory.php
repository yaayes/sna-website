<?php

namespace Database\Factories;

use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Coupon>
 */
class CouponFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper($this->faker->unique()->lexify('??????')),
            'scope' => Coupon::SCOPE_ADHESION,
            'description' => $this->faker->optional()->sentence(),
            'discount_cents' => 2000,
            'max_uses' => null,
            'expires_at' => null,
            'is_active' => true,
            'is_default' => false,
            'is_sent_in_email' => false,
        ];
    }

    public function forRenewal(): static
    {
        return $this->state(['scope' => Coupon::SCOPE_RENEWAL]);
    }

    public function asDefault(): static
    {
        return $this->state(['is_default' => true]);
    }

    public function sentInEmail(): static
    {
        return $this->state(['is_sent_in_email' => true]);
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subDay()]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function exhausted(): static
    {
        return $this->state(['max_uses' => 1])->afterCreating(
            fn (Coupon $coupon) => AidantAdhesionForm::factory()->completed()->create(['coupon_id' => $coupon->id]),
        );
    }
}
