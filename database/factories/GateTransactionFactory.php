<?php

namespace Database\Factories;

use App\Enums\GateTransactionDirection;
use App\Enums\GateTransactionSubjectType;
use App\Models\Gate;
use App\Models\GateTransaction;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GateTransaction>
 */
class GateTransactionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subject_type' => GateTransactionSubjectType::Member->value,
            'subject_id' => Member::factory(),
            'direction' => GateTransactionDirection::Entry,
            'gate_id' => Gate::factory(),
            'at' => now(),
            'flags' => [],
        ];
    }
}
