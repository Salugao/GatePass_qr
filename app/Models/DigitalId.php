<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['secret_encrypted'])]
class DigitalId extends Model
{
    protected $fillable = [
        'user_id',
        'member_id',
        'credential_uuid',
        'status',
        'token_version',
        'valid_until',
        'issued_by',
        'secret_encrypted',
        'key_version',
    ];

    protected function casts(): array
    {
        return [
            'valid_until' => 'datetime',
            'key_version' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
