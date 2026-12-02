<?php

namespace Database\Factories;

use App\Models\BusinessRequest;
use App\Models\BusinessRequestRecipient;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BusinessRequestRecipient>
 */
class BusinessRequestRecipientFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'business_request_id' => BusinessRequest::factory(),
            'user_id' => User::factory(),
            'delivery_status' => 'pending',
            'email_status' => 'pending',
        ];
    }
}
