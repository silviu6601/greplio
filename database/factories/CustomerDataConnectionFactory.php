<?php

namespace Database\Factories;

use App\Models\CustomerDataConnection;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerDataConnection>
 */
class CustomerDataConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $token = CustomerDataConnection::generateToken();

        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->company().' connection',
            'source_type' => 'custom',
            'external_location_mapping' => null,
            'token_hash' => CustomerDataConnection::hashToken($token),
            'token_preview' => CustomerDataConnection::tokenPreview($token),
            'status' => 'active',
        ];
    }
}
