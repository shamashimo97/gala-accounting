<?php

namespace Database\Factories;

use App\Models\Landlord;
use App\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
{
    public function definition(): array
    {
        $unit = (string) fake()->unique()->numberBetween(100, 9999);

        return [
            'landlord_id' => Landlord::factory(),
            'official_name' => "Urban Oasis {$unit}",
            'building' => 'Urban Oasis',
            'unit_no' => $unit,
            'community' => 'Business Bay',
            'status' => 'active',
        ];
    }
}
