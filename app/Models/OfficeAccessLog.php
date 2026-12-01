<?php

namespace App\Models;

use Database\Factories\OfficeAccessLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OfficeAccessLog extends Model
{
    /** @use HasFactory<OfficeAccessLogFactory> */
    use HasFactory;

    protected $fillable = [
        'member_id',
        'visitor_registration_id',
        'gate_pass_id',
        'office_id',
        'actor_id',
        'accessed_at',
        'result',
        'direction',
        'flags',
    ];

    protected function casts(): array
    {
        return ['accessed_at' => 'datetime', 'flags' => 'array'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function visitorRegistration(): BelongsTo
    {
        return $this->belongsTo(VisitorRegistration::class);
    }

    public function gatePass(): BelongsTo
    {
        return $this->belongsTo(GatePass::class);
    }
}
