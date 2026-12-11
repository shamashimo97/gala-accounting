<?php

namespace Database\Factories;

use App\Models\Landlord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Landlord>
 */
class LandlordFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fn () => sprintf('LL%04d', ((int) substr((string) Landlord::max('code'), 2)) + 1),
            'legal_name' => fake()->company(),
            'type' => 'company',
            'vat_registered' => false,
            'status' => 'active',
        ];
    }

    public function vatRegistered(): static
    {
        return $this->state(['vat_registered' => true, 'trn' => '100'.fake()->numerify('############')]);
    }
}
