<?php

namespace Database\Factories;

use App\Models\BusinessContentItem;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BusinessContentItem>
 */
class BusinessContentItemFactory extends Factory
{
    protected $model = BusinessContentItem::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'tenant_id' => Location::factory(),
            'location_id' => Location::factory(),
            'content_type' => 'gbp_post',
            'status' => 'draft',
            'title' => $this->faker->sentence(),
            'summary' => $this->faker->sentence(),
            'body' => $this->faker->paragraph(),
            'destination' => 'google_business_profile',
            'dedupe_key' => hash('sha256', (string) Str::uuid()),
        ];
    }
}
