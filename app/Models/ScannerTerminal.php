<?php

namespace App\Models;

use Database\Factories\ScannerTerminalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScannerTerminal extends Model
{
    /** @use HasFactory<ScannerTerminalFactory> */
    use HasFactory;

    protected $fillable = [
        'device_id',
        'actor_id',
        'gate_id',
        'last_seen_at',
        'pending_scan_count',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'pending_scan_count' => 'integer',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }
}
