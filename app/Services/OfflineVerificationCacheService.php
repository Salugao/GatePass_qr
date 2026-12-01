<?php

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\GateTransactionSubjectType;
use App\Enums\LabPermitStatus;
use App\Models\DigitalId;
use App\Models\Member;
use App\Models\OccupancyPresence;
use App\Models\OccupancyState;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Storage;

class OfflineVerificationCacheService
{
    public function __construct(private QrTokenService $tokens) {}

    /**
     * @return array{
     *     actorId: int,
     *     generatedAt: string,
     *     expiresAt: string,
     *     records: list<array{
     *         idRef: string,
     *         status: string,
     *         keyVersion: int,
     *         validUntil: string|null,
     *         memberName: string|null,
     *         memberType: string|null,
     *         photoUrl: string|null,
     *         accessLevel: list<string>,
     *         lastDirection: string|null,
     *         timeSteps: array<string, string>
     *     }>,
     *     revokedIds: list<string>
     * }
     */
    public function createSnapshot(User $actor, ?DateTimeInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $currentStep = intdiv($now->getTimestamp(), 30);
        $records = [];
        $revokedIds = [];

        $digitalIds = DigitalId::query()
            ->with(['member.user', 'member.blacklists', 'member.labPermits.laboratory', 'user.zoneAuthorizations'])
            ->orderBy('id')
            ->get();
        $lastDirections = OccupancyPresence::query()
            ->where('subject_type', GateTransactionSubjectType::Member->value)
            ->whereIn('subject_id', $digitalIds->pluck('member_id')->filter())
            ->pluck('direction', 'subject_id');

        foreach ($digitalIds as $digitalId) {
            $member = $digitalId->member;
            $eligible = $this->isEligible($digitalId, $member, $now);

            if (! $eligible) {
                $revokedIds[] = $digitalId->credential_uuid;
            }

            $timeSteps = [];

            if ($eligible) {
                for ($step = $currentStep - 1; $step <= $currentStep + 9; $step++) {
                    if ($digitalId->valid_until && $step * 30 >= $digitalId->valid_until->getTimestamp()) {
                        continue;
                    }

                    $token = $this->tokens->generateToken($digitalId, new DateTimeImmutable('@'.($step * 30)));
                    $payload = $this->tokens->parseToken($token);

                    if ($payload !== null) {
                        $timeSteps[(string) $step] = $payload['HMAC'];
                    }
                }
            }

            $records[] = [
                'idRef' => $digitalId->credential_uuid,
                'status' => $eligible ? 'active' : 'inactive',
                'keyVersion' => (int) $digitalId->key_version,
                'validUntil' => $digitalId->valid_until?->toIso8601String(),
                'memberName' => $member?->name,
                'memberType' => $member?->type->value,
                'photoUrl' => $member?->photo_url && Storage::disk('local')->exists($member->photo_url)
                    ? route('institutional-members.photo', $member)
                    : null,
                'accessLevel' => $member ? $this->accessLevelsFor($member, $now) : [],
                'lastDirection' => $member ? ($lastDirections[$member->id] ?? null) : null,
                'timeSteps' => $timeSteps,
            ];
        }

        return [
            'actorId' => $actor->id,
            'generatedAt' => $now->toIso8601String(),
            'expiresAt' => $now->addMinutes(5)->toIso8601String(),
            'timezone' => config('app.timezone'),
            'currentOccupancy' => (int) OccupancyState::query()->whereKey(1)->value('current_count'),
            'records' => $records,
            'revokedIds' => array_values(array_unique($revokedIds)),
            'curfew' => [
                'closingTime' => config('gate_access.closing_time'),
                'openingTime' => config('gate_access.opening_time'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{
     *     result: string,
     *     reason: string|null,
     *     message: string,
     *     memberName: string|null,
     *     photoUrl: string|null,
     *     memberType: string|null,
     *     accessLevel: list<string>,
     *     offlineVerified: bool
     * }
     */
    public function verifyToken(array $snapshot, string $token, DateTimeInterface $now, int $actorId): array
    {
        if (($snapshot['actorId'] ?? null) !== $actorId
            || ! is_string($snapshot['generatedAt'] ?? null)
            || ! is_string($snapshot['expiresAt'] ?? null)) {
            return $this->denied('cache_unavailable');
        }

        $now = CarbonImmutable::instance($now);
        $generatedAt = CarbonImmutable::parse($snapshot['generatedAt']);
        $expiresAt = CarbonImmutable::parse($snapshot['expiresAt']);

        if ($now->lt($generatedAt->subSeconds(30)) || $now->gt($expiresAt)) {
            return $this->denied('cache_expired');
        }

        $payload = $this->tokens->parseToken($token);

        if ($payload === null) {
            return $this->denied('invalid_format');
        }

        $records = $snapshot['records'] ?? [];
        $record = is_array($records)
            ? collect($records)->first(fn ($item) => is_array($item) && ($item['idRef'] ?? null) === $payload['idRef'])
            : null;

        if (! is_array($record)) {
            $revokedIds = $snapshot['revokedIds'] ?? [];

            return $this->denied(
                is_array($revokedIds) && in_array($payload['idRef'], $revokedIds, true) ? 'inactive_id' : 'invalid_format',
            );
        }

        if (($record['status'] ?? null) !== 'active') {
            return $this->denied('inactive_id', $record);
        }

        $validUntil = $record['validUntil'] ?? null;

        if (is_string($validUntil) && $now->gte(CarbonImmutable::parse($validUntil))) {
            return $this->denied('inactive_id', $record);
        }

        $currentStep = intdiv($now->getTimestamp(), 30);

        if (abs($payload['timeStep'] - $currentStep) > 1) {
            return $this->denied('expired_token', $record);
        }

        $timeSteps = $record['timeSteps'] ?? [];
        $expectedSignature = is_array($timeSteps) ? ($timeSteps[(string) $payload['timeStep']] ?? null) : null;

        if (! is_string($expectedSignature) || ! hash_equals($expectedSignature, $payload['HMAC'])) {
            return $this->denied('invalid_format');
        }

        return [
            'result' => 'verified',
            'reason' => null,
            'message' => 'Verified offline · reconnect to sync this scan.',
            'memberName' => $record['memberName'] ?? null,
            'photoUrl' => $record['photoUrl'] ?? null,
            'memberType' => $record['memberType'] ?? null,
            'accessLevel' => $record['accessLevel'] ?? [],
            'offlineVerified' => true,
        ];
    }

    private function isEligible(DigitalId $digitalId, ?Member $member, CarbonImmutable $now): bool
    {
        if ($digitalId->status !== 'active'
            || ! is_string($digitalId->secret_encrypted)
            || $member === null
            || ! in_array($member->type->value, ['faculty', 'staff'], true)
            || $member->enrollment_status !== EnrollmentStatus::Active
            || ($digitalId->valid_until && $digitalId->valid_until->lte($now))
            || ($digitalId->user && ! $digitalId->user->is_active)
            || ($member->user && ! $member->user->is_active)) {
            return false;
        }

        return ! $member->blacklists->contains(
            fn ($blacklist): bool => $blacklist->is_active
                && (! $blacklist->expires_at || $blacklist->expires_at->gt($now)),
        );
    }

    /**
     * @return list<string>
     */
    public function accessLevelsFor(Member $member, CarbonImmutable $now): array
    {
        $levels = ['Campus'];

        foreach ($member->labPermits as $permit) {
            if ($permit->status !== LabPermitStatus::Approved
                || ($permit->valid_from && $permit->valid_from->gt($now))
                || ($permit->valid_until && $permit->valid_until->lte($now))
                || ! $permit->laboratory) {
                continue;
            }

            $levels[] = 'Laboratory: '.$permit->laboratory->name;
        }

        foreach ($member->user?->zoneAuthorizations ?? collect() as $authorization) {
            $levels[] = ucfirst($authorization->zone);
        }

        return array_values(array_unique($levels));
    }

    /**
     * @param  array<string, mixed>|null  $record
     * @return array{
     *     result: string,
     *     reason: string,
     *     message: string,
     *     memberName: string|null,
     *     photoUrl: string|null,
     *     memberType: string|null,
     *     accessLevel: list<string>,
     *     offlineVerified: bool
     * }
     */
    private function denied(string $reason, ?array $record = null): array
    {
        return [
            'result' => 'denied',
            'reason' => $reason,
            'message' => match ($reason) {
                'inactive_id' => 'Access Denied - Inactive ID',
                'expired_token' => 'QR expired. Ask the holder to refresh the live app.',
                'cache_expired' => 'Offline verification data expired. Reconnect and sync.',
                'cache_unavailable' => 'Offline verification data is not available for this account.',
                default => 'Invalid Format - Please re-scan.',
            },
            'memberName' => $record['memberName'] ?? null,
            'photoUrl' => $record['photoUrl'] ?? null,
            'memberType' => $record['memberType'] ?? null,
            'accessLevel' => $record['accessLevel'] ?? [],
            'offlineVerified' => true,
        ];
    }
}
