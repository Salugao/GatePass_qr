<?php

namespace App\Models;

use Database\Factories\GateAlertFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GateAlert extends Model
{
    /** @use HasFactory<GateAlertFactory> */
    use HasFactory;

    protected $fillable = ['type', 'priority', 'message', 'metadata', 'created_by', 'resolved_at'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(SecurityNotificationRead::class, 'gate_alert_id');
    }
}
