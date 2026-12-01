<?php

namespace App\Models;

use App\Enums\GateTransactionDirection;
use Database\Factories\GateTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GateTransaction extends Model
{
    /** @use HasFactory<GateTransactionFactory> */
    use HasFactory;

    protected $fillable = [
        'subject_type',
        'subject_id',
        'direction',
        'gate_id',
        'at',
        'flags',
        'actor_id',
        'scan_uuid',
    ];

    protected function casts(): array
    {
        return [
            'direction' => GateTransactionDirection::class,
            'at' => 'datetime',
            'flags' => 'array',
        ];
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class, 'subject_id');
    }
}
