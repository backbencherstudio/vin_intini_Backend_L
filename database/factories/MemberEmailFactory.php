<?php

namespace Database\Factories;

use App\Models\MemberEmail;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MemberEmail>
 */
class MemberEmailFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sent_by' => User::factory(),
            'subject' => fake()->sentence(5),
            'heading' => fake()->sentence(4),
            'message' => fake()->paragraph(),
            'button_label' => null,
            'button_url' => null,
            'status' => MemberEmail::STATUS_SENDING,
            'recipient_count' => 0,
            'sent_count' => 0,
        ];
    }
}
