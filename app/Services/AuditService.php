<?php

namespace App\Services;

use App\Models\AuditLog;

class AuditService
{
    /**
     * @param array{
     *     actorId: int|null,
     *     action: string,
     *     entity: string,
     *     entityId: int|null,
     *     ip: string|null,
     *     metadata?: array<string, mixed>|null
     * } $event
     */
    public function logAudit(array $event): AuditLog
    {
        return AuditLog::create([
            'actor_id' => $event['actorId'],
            'action' => $event['action'],
            'subject_type' => $event['entity'],
            'subject_id' => $event['entityId'],
            'details' => $event['metadata'] ?? null,
            'ip_address' => $event['ip'],
            'created_at' => now(),
        ]);
    }
}
