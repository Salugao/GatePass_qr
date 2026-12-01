<?php

namespace App\Models;

use Database\Factories\LabAccessLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabAccessLog extends Model
{
    /** @use HasFactory<LabAccessLogFactory> */
    use HasFactory;

    protected $fillable = [
        'member_id',
        'laboratory_id',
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

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
