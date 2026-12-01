<?php

namespace Database\Factories;

use App\Enums\GateTransactionDirection;
use App\Enums\GateTransactionSubjectType;
use App\Models\Gate;
use App\Models\GateTransaction;
use App\Models\Member;
use App\Models\OccupancyPresence;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OccupancyPresence>
 */
class OccupancyPresenceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subject_type' => GateTransactionSubjectType::Member,
            'subject_id' => Member::factory(),
            'direction' => GateTransactionDirection::Entry,
            'gate_id' => Gate::factory(),
            'last_transaction_id' => GateTransaction::factory(),
            'last_at' => now(),
        ];
    }
}
