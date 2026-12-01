<?php

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\GateTransactionSubjectType;
use App\Exceptions\TokenAlreadyConsumed;
use App\Models\AccessEvent;
use App\Models\DigitalId;
use App\Models\Gate;
use App\Models\Member;
use App\Models\ScannerTerminal;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DigitalIdVerificationService
{
    public function __construct(
        private QrTokenService $tokens,
        private DigitalIdSecretService $secrets,
        private OfflineVerificationCacheService $offlineCache,
        private GateTransactionService $transactions,
    ) {}

    /**
     * @return array{
     *     result: string,
     *     reason: string|null,
     *     message: string,
     *     memberName: string|null,
     *     photoUrl: string|null,
     *     memberType: string|null,
     *     accessLevel: list<string>,
     *     offlineVerified: bool,
     *     direction?: string|null,
     *     occupancy?: int|null,
     *     anomaly?: string|null,
     *     capacityAlert?: bool,
     *     highPriorityAlert?: bool
     * }
     */
    public function verifyOnline(
        User $actor,
        string $token,
        string $zone,
        string $location,
        string $deviceId,
        string $scanId,
        ?int $gateId = null,
        ?string $requestedDirection = null,
        array $supervisor = [],
        ?string $ip = null,
        ?DateTimeInterface $now = null,
    ): array {
        $now = CarbonImmutable::instance($now ?? now())->timezone(config('app.timezone'));

        return DB::transaction(function () use ($actor, $token, $zone, $location, $deviceId, $scanId, $gateId, $requestedDirection, $supervisor, $ip, $now): array {
            $payload = $this->tokens->parseToken($token);
            $digitalId = $payload
                ? DigitalId::query()
                    ->with(['member.user.zoneAuthorizations', 'member.blacklists', 'member.labPermits.laboratory', 'user.zoneAuthorizations'])
                    ->where('credential_uuid', $payload['idRef'])
                    ->first()
                : null;
            $member = $digitalId?->member;
            $gate = $gateId ? Gate::query()->where('status', 'active')->find($gateId) : null;

            if (! $this->canScanZone($actor, $zone)) {
                $result = $this->denied('zone_not_authorized');
            } elseif ($payload === null || $digitalId === null) {
                $result = $this->denied('invalid_format');
            } elseif (! is_string($digitalId->secret_encrypted)
                || ! $this->tokens->verifySignature($token, $this->secrets->decrypt($digitalId->secret_encrypted))) {
                $result = $this->denied('invalid_format');
            } elseif ($member === null || ! in_array($member->type->value, ['faculty', 'staff'], true)) {
                $result = $this->denied('member_type_not_allowed', $digitalId, $now);
            } elseif ($this->isInactive($digitalId, $member, $now)) {
                $result = $this->denied('inactive_id', $digitalId, $now);
            } elseif (! $this->isWithinTokenLifetime($payload['timeStep'], $now)) {
                $result = $this->denied('expired_token', $digitalId, $now);
            } elseif ($this->isBlacklisted($member, $now)) {
                $result = $this->denied('blacklisted', $digitalId, $now);
                $result['message'] = 'HIGH PRIORITY: Blacklisted individual. Deny access and notify the supervisor.';
                $result['highPriorityAlert'] = true;
                $this->transactions->alertBlacklistedAttempt(
                    $actor,
                    GateTransactionSubjectType::Member,
                    $member->id,
                    $gate,
                    $ip,
                );
            } elseif ($zone === 'campus' && $gate === null) {
                $result = $this->denied('gate_required', $digitalId, $now);
            } else {
                $result = [
                    'result' => 'verified',
                    'reason' => null,
                    'message' => 'Verified',
                    'memberName' => $member->name,
                    'photoUrl' => $this->photoUrl($member),
                    'memberType' => $member->type->value,
                    'accessLevel' => $this->offlineCache->accessLevelsFor($member, $now),
                    'offlineVerified' => false,
                    'direction' => null,
                    'occupancy' => null,
                    'anomaly' => null,
                    'capacityAlert' => false,
                    'highPriorityAlert' => false,
                ];

                if ($zone === 'campus' && $gate) {
                    try {
                        $transaction = DB::transaction(function () use ($actor, $gate, $member, $scanId, $requestedDirection, $now, $supervisor, $ip, $digitalId, $payload, $deviceId): array {
                            $transaction = $this->transactions->record(
                                $actor,
                                $gate,
                                GateTransactionSubjectType::Member,
                                $member->id,
                                $scanId,
                                $requestedDirection,
                                at: $now,
                                supervisor: $supervisor,
                                ip: $ip,
                            );

                            if ($transaction['allowed'] && ! $this->consumeToken($digitalId, $payload['timeStep'], $deviceId, $now)) {
                                throw new TokenAlreadyConsumed;
                            }

                            return $transaction;
                        });
                    } catch (TokenAlreadyConsumed) {
                        $result = $this->denied('token_replayed', $digitalId, $now);
                        $transaction = null;
                    }

                    if ($transaction !== null && ! $transaction['allowed']) {
                        $result = $this->denied($transaction['reason'] ?? 'access_denied', $digitalId, $now);
                        $result['message'] = $transaction['message'];
                    }

                    if ($transaction !== null) {
                        $result['direction'] = $transaction['direction'];
                        $result['occupancy'] = $transaction['occupancy'];
                        $result['anomaly'] = $transaction['anomaly'];
                        $result['capacityAlert'] = $transaction['capacityAlert'];
                    }
                } elseif (! $this->consumeToken($digitalId, $payload['timeStep'], $deviceId, $now)) {
                    $result = $this->denied('token_replayed', $digitalId, $now);
                }
            }

            $this->recordScan(
                $actor,
                $digitalId,
                $zone,
                $gate?->name ?? $location,
                $deviceId,
                $scanId,
                $result,
                $now,
                false,
            );

            return $result;
        });
    }

    /**
     * @param list<array{
     *     scanId: string,
     *     deviceId: string,
     *     actorId: int,
     *     idRef?: string|null,
     *     token?: string|null,
     *     gateId?: int|null,
     *     direction?: string|null,
     *     result: string,
     *     reason?: string|null,
     *     zone: string,
     *     location: string,
     *     scannedAt: string
     * }> $events
     */
    public function storeOfflineScans(User $actor, array $events): int
    {
        $storedCount = 0;
        $storedByDevice = [];

        foreach ($events as $event) {
            if ($event['actorId'] !== $actor->id) {
                throw ValidationException::withMessages([
                    'events' => 'Offline scans can only be uploaded by the operator who recorded them.',
                ]);
            }

            $wasStored = DB::transaction(function () use ($actor, $event): bool {
                if (AccessEvent::query()->where('scan_uuid', $event['scanId'])->exists()) {
                    return false;
                }

                $digitalId = isset($event['idRef'])
                    ? DigitalId::query()->with(['member.blacklists'])->where('credential_uuid', $event['idRef'])->first()
                    : null;
                $member = $digitalId?->member;
                $isAuthorizedForZone = $this->canScanZone($actor, $event['zone']);
                $result = $isAuthorizedForZone ? $event['result'] : 'denied';
                $reason = $isAuthorizedForZone ? ($event['reason'] ?? null) : 'zone_not_authorized';
                $direction = 'verification';
                $scannedAt = CarbonImmutable::parse($event['scannedAt']);

                if ($result === 'verified') {
                    $token = $event['token'] ?? null;
                    $payload = is_string($token) ? $this->tokens->parseToken($token) : null;
                    $hasValidToken = $this->hasValidOfflineToken($token, $payload, $digitalId, $scannedAt);

                    if (! $digitalId || ! $member || ! $hasValidToken) {
                        $result = 'denied';
                        $reason = 'invalid_format';
                    } elseif (! in_array($member->type->value, ['faculty', 'staff'], true)) {
                        $result = 'denied';
                        $reason = 'member_type_not_allowed';
                    } elseif ($this->isInactive($digitalId, $member, CarbonImmutable::instance(now()))) {
                        $result = 'denied';
                        $reason = 'inactive_id';
                    } elseif ($this->isBlacklisted($member, CarbonImmutable::instance(now()))) {
                        $result = 'denied';
                        $reason = 'blacklisted';
                        $gate = isset($event['gateId'])
                            ? Gate::query()->where('status', 'active')->find($event['gateId'])
                            : null;
                        $this->transactions->alertBlacklistedAttempt(
                            $actor,
                            GateTransactionSubjectType::Member,
                            $member->id,
                            $gate,
                            null,
                        );
                    } elseif (! $this->consumeToken($digitalId, $payload['timeStep'], $event['deviceId'], $scannedAt)) {
                        $result = 'denied';
                        $reason = 'token_replayed';
                    } elseif ($event['zone'] === 'campus') {
                        $gate = isset($event['gateId'])
                            ? Gate::query()->where('status', 'active')->find($event['gateId'])
                            : null;

                        if (! $gate) {
                            $result = 'denied';
                            $reason = 'gate_required';
                        } else {
                            $transaction = $this->transactions->record(
                                $actor,
                                $gate,
                                GateTransactionSubjectType::Member,
                                $member->id,
                                $event['scanId'],
                                $event['direction'] ?? null,
                                flags: ['offline_verified' => true],
                                at: $scannedAt,
                            );

                            if ($transaction['allowed']) {
                                $direction = $transaction['direction'] ?? 'verification';
                                $reason = $transaction['anomaly'];
                            } else {
                                $result = 'denied';
                                $reason = $transaction['reason'] ?? 'offline_transaction_denied';
                            }
                        }
                    } else {
                        $reason = null;
                    }
                }

                AccessEvent::query()->create([
                    'user_id' => $digitalId?->user_id,
                    'digital_id_id' => $digitalId?->id,
                    'visitor_registration_id' => null,
                    'gate_pass_id' => null,
                    'actor_id' => $actor->id,
                    'credential_type' => 'digital_id',
                    'device_id' => $event['deviceId'],
                    'scan_uuid' => $event['scanId'],
                    'offline_verified' => true,
                    'zone' => $event['zone'],
                    'direction' => $direction,
                    'location' => $event['location'],
                    'result' => $result === 'verified' ? 'allowed' : 'denied',
                    'anomaly' => $reason,
                    'scanned_at' => $scannedAt,
                ]);

                return true;
            });

            if ($wasStored) {
                $storedCount++;
                $storedByDevice[$event['deviceId']] = ($storedByDevice[$event['deviceId']] ?? 0) + 1;
            }
        }

        foreach ($storedByDevice as $deviceId => $count) {
            $terminal = ScannerTerminal::query()->where('device_id', $deviceId)->first();

            if (! $terminal) {
                continue;
            }

            $terminal->pending_scan_count = max(0, $terminal->pending_scan_count - $count);
            $terminal->last_seen_at = now();
            if ($terminal->pending_scan_count === 0) {
                $terminal->last_synced_at = now();
            }
            $terminal->save();
        }

        return $storedCount;
    }

    private function isInactive(DigitalId $digitalId, Member $member, CarbonImmutable $now): bool
    {
        if ($digitalId->status !== 'active'
            || ($digitalId->valid_until && $digitalId->valid_until->lte($now))
            || $member->enrollment_status !== EnrollmentStatus::Active
            || ($digitalId->user && ! $digitalId->user->is_active)
            || ($member->user && ! $member->user->is_active)) {
            return true;
        }

        return false;
    }

    /**
     * @param  array{idRef: string, timeStep: int, HMAC: string}|null  $payload
     */
    private function hasValidOfflineToken(
        mixed $token,
        ?array $payload,
        ?DigitalId $digitalId,
        CarbonImmutable $scannedAt,
    ): bool {
        if (! is_string($token)
            || $payload === null
            || $digitalId === null
            || $payload['idRef'] !== $digitalId->credential_uuid
            || ! is_string($digitalId->secret_encrypted)
            || ! $this->isWithinTokenLifetime($payload['timeStep'], $scannedAt)) {
            return false;
        }

        return $this->tokens->verifyToken(
            $token,
            $this->secrets->decrypt($digitalId->secret_encrypted),
            $scannedAt,
        );
    }

    private function isBlacklisted(Member $member, CarbonImmutable $now): bool
    {
        return $member->blacklists->contains(
            fn ($blacklist): bool => $blacklist->is_active
                && (! $blacklist->expires_at || $blacklist->expires_at->gt($now)),
        );
    }

    private function consumeToken(DigitalId $digitalId, int $timeStep, string $deviceId, CarbonImmutable $usedAt): bool
    {
        $retentionSeconds = (int) config('digital_id.token_ttl_seconds', 43200) + 60;
        DB::table('digital_id_token_uses')->where('used_at', '<', now()->subSeconds($retentionSeconds))->delete();

        return DB::table('digital_id_token_uses')->insertOrIgnore([
            'digital_id_id' => $digitalId->id,
            'time_step' => $timeStep,
            'device_id' => $deviceId,
            'used_at' => $usedAt,
        ]) === 1;
    }

    private function isWithinTokenLifetime(int $timeStep, CarbonImmutable $now): bool
    {
        $validitySeconds = max(1, (int) config('digital_id.token_ttl_seconds', 43200));
        $issuedAt = $timeStep * 30;
        $nowTimestamp = $now->getTimestamp();

        return $nowTimestamp >= $issuedAt && $nowTimestamp < $issuedAt + $validitySeconds;
    }

    private function canScanZone(User $actor, string $zone): bool
    {
        return $actor->role === 'administrator'
            || ($zone === 'campus' && $actor->role === 'security')
            || ($zone === 'laboratory' && $actor->role === 'laboratory')
            || ($zone === 'office' && $actor->role === 'office');
    }

    private function photoUrl(Member $member): ?string
    {
        return $member->photo_url && Storage::disk('local')->exists($member->photo_url)
            ? route('institutional-members.photo', $member)
            : null;
    }

    /**
     * @param array{
     *     result: string,
     *     reason: string|null,
     *     message: string,
     *     memberName: string|null,
     *     photoUrl: string|null,
     *     memberType: string|null,
     *     accessLevel: list<string>,
     *     offlineVerified: bool
     * } $result
     */
    private function recordScan(
        User $actor,
        ?DigitalId $digitalId,
        string $zone,
        string $location,
        string $deviceId,
        string $scanId,
        array $result,
        CarbonImmutable $scannedAt,
        bool $offlineVerified,
    ): void {
        AccessEvent::query()->firstOrCreate(
            ['scan_uuid' => $scanId],
            [
                'user_id' => $digitalId?->user_id,
                'digital_id_id' => $digitalId?->id,
                'visitor_registration_id' => null,
                'gate_pass_id' => null,
                'actor_id' => $actor->id,
                'credential_type' => 'digital_id',
                'device_id' => $deviceId,
                'offline_verified' => $offlineVerified,
                'zone' => $zone,
                'direction' => $result['direction'] ?? ($result['result'] === 'denied' ? 'denied' : 'verification'),
                'location' => $location,
                'result' => $result['result'] === 'verified' ? 'allowed' : 'denied',
                'anomaly' => $result['reason'],
                'scanned_at' => $scannedAt,
            ],
        );
    }

    /**
     * @return array{
     *     result: string,
     *     reason: string,
     *     message: string,
     *     memberName: string|null,
     *     photoUrl: string|null,
     *     memberType: string|null,
     *     accessLevel: list<string>,
     *     offlineVerified: bool,
     *     direction?: string|null,
     *     occupancy?: int|null,
     *     anomaly?: string|null,
     *     capacityAlert?: bool,
     *     highPriorityAlert?: bool
     * }
     */
    private function denied(string $reason, ?DigitalId $digitalId = null, ?CarbonImmutable $now = null): array
    {
        $member = $digitalId?->member;
        $now ??= CarbonImmutable::now();

        return [
            'result' => 'denied',
            'reason' => $reason,
            'message' => match ($reason) {
                'inactive_id' => 'Access Denied - Inactive ID',
                'member_type_not_allowed' => 'Only faculty and staff Digital IDs are accepted by this scanner.',
                'expired_token' => 'QR expired. Ask the holder to refresh the live app.',
                'zone_not_authorized' => 'Access Denied - This terminal cannot scan that area.',
                'gate_required' => 'Select an active gate before scanning a campus credential.',
                'token_replayed' => 'This QR token has already been used. Ask the holder to refresh it.',
                default => 'Invalid Format - Please re-scan.',
            },
            'memberName' => $member?->name,
            'photoUrl' => $member ? $this->photoUrl($member) : null,
            'memberType' => $member?->type->value,
            'accessLevel' => $member ? $this->offlineCache->accessLevelsFor($member, $now) : [],
            'offlineVerified' => false,
            'direction' => null,
            'occupancy' => null,
            'anomaly' => null,
            'capacityAlert' => false,
            'highPriorityAlert' => false,
        ];
    }
}
