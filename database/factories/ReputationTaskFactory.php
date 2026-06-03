<?php

namespace Database\Factories;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Models\Location;
use App\Models\ReputationTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReputationTask>
 */
class ReputationTaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'task_type' => fake()->randomElement(array_keys(ReputationTaskType::options())),
            'status' => ReputationTaskStatus::OPEN,
            'title' => fake()->sentence(4),
            'description' => fake()->optional()->sentence(),
            'due_at' => fake()->optional()->dateTimeBetween('now', '+14 days'),
            'completed_at' => null,
            'assigned_to_user_id' => null,
            'proof_upload_path' => null,
            'recurrence' => null,
            'source' => 'manual',
            'source_key' => null,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function overdue(): static
    {
        return $this->state(fn (): array => [
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->subDay(),
        ]);
    }
}
