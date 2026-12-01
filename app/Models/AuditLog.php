<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use LogicException;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = ['actor_id', 'action', 'subject_type', 'subject_id', 'details', 'ip_address', 'created_at'];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            static::recordBlockedMutation('update');
            throw new LogicException('Audit logs cannot be updated.');
        });

        static::deleting(static function (): never {
            static::recordBlockedMutation('delete');
            throw new LogicException('Audit logs cannot be deleted.');
        });
    }

    private static function recordBlockedMutation(string $operation): void
    {
        Log::warning('Blocked audit log mutation attempt.', [
            'operation' => $operation,
        ]);

        self::query()->create([
            'action' => 'audit.mutation_blocked',
            'subject_type' => self::class,
            'details' => ['operation' => $operation],
            'created_at' => now(),
        ]);
    }

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
