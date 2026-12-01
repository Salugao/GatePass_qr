<?php

namespace App\Models;

use App\Enums\LabPermitStatus;
use Database\Factories\LabPermitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabPermit extends Model
{
    /** @use HasFactory<LabPermitFactory> */
    use HasFactory;

    protected $fillable = [
        'member_id',
        'laboratory_id',
        'status',
        'valid_from',
        'valid_until',
        'approved_by',
        'decision_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => LabPermitStatus::class,
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
