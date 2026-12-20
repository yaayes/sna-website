<?php

namespace Database\Factories;

use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Member>
 */
class MemberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $prenom = fake()->firstName();
        $nom = fake()->lastName();

        return [
            'email' => Member::normalizeEmail(fake()->unique()->safeEmail()),
            'name_key' => Member::nameKey($prenom, $nom),
            'prenom' => $prenom,
            'nom' => $nom,
        ];
    }
}
