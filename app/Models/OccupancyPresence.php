<?php

namespace App\Models;

use App\Enums\GateTransactionDirection;
use App\Enums\GateTransactionSubjectType;
use Database\Factories\OccupancyPresenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OccupancyPresence extends Model
{
    /** @use HasFactory<OccupancyPresenceFactory> */
    use HasFactory;

    protected $fillable = [
        'subject_type',
        'subject_id',
        'direction',
        'gate_id',
        'last_transaction_id',
        'last_at',
    ];

    protected function casts(): array
    {
        return [
            'subject_type' => GateTransactionSubjectType::class,
            'direction' => GateTransactionDirection::class,
            'last_at' => 'datetime',
        ];
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }

    public function lastTransaction(): BelongsTo
    {
        return $this->belongsTo(GateTransaction::class, 'last_transaction_id');
    }

    public function occupancyUnits(): int
    {
        return max(1, (int) ($this->lastTransaction?->flags['occupancy_units'] ?? 1));
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'subject_id');
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class, 'subject_id');
    }
}
