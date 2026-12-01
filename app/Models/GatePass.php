<?php

namespace App\Models;

use App\Enums\GatePassUsage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatePass extends Model
{
    protected $attributes = [
        'status' => 'active',
        'usage' => 'single',
        'group_size' => 1,
        'delivery_status' => 'pending',
    ];

    protected $fillable = [
        'visitor_registration_id', 'pass_uuid', 'status', 'usage', 'allowed_gate', 'allowed_gate_id',
        'valid_from', 'expires_at', 'entered_at', 'exited_at', 'pass_code', 'group_size', 'delivery_status',
        'validity_reason', 'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'usage' => GatePassUsage::class,
            'valid_from' => 'datetime',
            'expires_at' => 'datetime',
            'entered_at' => 'datetime',
            'exited_at' => 'datetime',
            'group_size' => 'integer',
        ];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(VisitorRegistration::class, 'visitor_registration_id');
    }

    public function allowedGate(): BelongsTo
    {
        return $this->belongsTo(Gate::class, 'allowed_gate_id');
    }
}
