<?php

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Models\DigitalId;
use App\Models\Member;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DigitalIdManagementService
{
    public function __construct(
        private DigitalIdSecretService $secrets,
        private AuditService $auditService,
    ) {}

    public function issue(Member $member, User $actor, ?string $ip): DigitalId
    {
        try {
            return DB::transaction(function () use ($member, $actor, $ip): DigitalId {
                $member = Member::query()->lockForUpdate()->findOrFail($member->id);
                $holder = $member->user()->lockForUpdate()->first();

                $this->ensureEligible($member, $holder);

                $activeId = $member->digitalIds()->where('status', 'active')->lockForUpdate()->first();

                if ($activeId) {
                    throw ValidationException::withMessages([
                        'digital_id' => 'This member already has an active Digital ID.',
                    ]);
                }

                $legacyActiveId = $holder
                    ? DigitalId::query()
                        ->where('user_id', $holder->id)
                        ->whereNull('member_id')
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->first()
                    : null;

                if ($legacyActiveId) {
                    $legacyActiveId->member_id = $member->id;
                    if (! $legacyActiveId->secret_encrypted) {
                        $legacyActiveId->secret_encrypted = $this->secrets->encrypt($this->secrets->generate());
                        $legacyActiveId->token_version = (int) $legacyActiveId->token_version + 1;
                    }
                    $legacyActiveId->key_version = max(1, (int) $legacyActiveId->key_version);
                    $legacyActiveId->save();
                    $digitalId = $legacyActiveId;
                } else {
                    $digitalId = $member->digitalIds()->create([
                        'user_id' => $holder?->id,
                        'credential_uuid' => (string) Str::uuid(),
                        'status' => 'active',
                        'token_version' => 1,
                        'key_version' => 1,
                        'secret_encrypted' => $this->secrets->encrypt($this->secrets->generate()),
                        'issued_by' => $actor->id,
                    ]);
                }

                $this->auditService->logAudit([
                    'actorId' => $actor->id,
                    'action' => 'digital_id.issued',
                    'entity' => DigitalId::class,
                    'entityId' => $digitalId->id,
                    'ip' => $ip,
                    'metadata' => ['member_id' => $member->id, 'key_version' => $digitalId->key_version],
                ]);

                return $digitalId;
            });
        } catch (QueryException $exception) {
            if ($this->isActiveMemberConstraintViolation($exception)) {
                throw ValidationException::withMessages([
                    'digital_id' => 'This member already has an active Digital ID.',
                ]);
            }

            throw $exception;
        }
    }

    public function ensureAccountCredential(User $user, ?string $ip): ?DigitalId
    {
        if (! $user->is_active) {
            return null;
        }

        return DB::transaction(function () use ($user, $ip): ?DigitalId {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $digitalId = $user->digitalIds()->where('status', 'active')->latest('id')->lockForUpdate()->first();

            if ($digitalId) {
                return $digitalId;
            }

            $digitalId = $user->digitalIds()->latest('id')->lockForUpdate()->first();

            if ($digitalId || $user->member()->exists()) {
                return $digitalId;
            }

            $digitalId = $user->digitalIds()->create([
                'credential_uuid' => (string) Str::uuid(),
                'status' => 'active',
                'token_version' => 1,
                'key_version' => 1,
                'secret_encrypted' => $this->secrets->encrypt($this->secrets->generate()),
                'issued_by' => $user->id,
            ]);

            $this->auditService->logAudit([
                'actorId' => $user->id,
                'action' => 'digital_id.issued',
                'entity' => DigitalId::class,
                'entityId' => $digitalId->id,
                'ip' => $ip,
                'metadata' => ['account_id' => $user->id, 'account_credential' => true, 'key_version' => $digitalId->key_version],
            ]);

            return $digitalId;
        });
    }

    /**
     * @param  array{status: string, valid_until?: string|null}  $data
     */
    public function update(DigitalId $digitalId, array $data, User $actor, ?string $ip): DigitalId
    {
        try {
            return DB::transaction(function () use ($digitalId, $data, $actor, $ip): DigitalId {
                $digitalId = DigitalId::query()->lockForUpdate()->findOrFail($digitalId->id);
                $originalStatus = $digitalId->status;
                $newStatus = $data['status'];

                if ($originalStatus === 'revoked' && $newStatus !== 'revoked') {
                    throw ValidationException::withMessages([
                        'status' => 'A revoked Digital ID cannot be reactivated.',
                    ]);
                }

                if ($newStatus === 'active') {
                    $member = Member::query()->lockForUpdate()->findOrFail($digitalId->member_id);
                    $this->ensureEligible($member, $member->user()->first());

                    $anotherActiveIdExists = $member->digitalIds()
                        ->where('status', 'active')
                        ->where('id', '!=', $digitalId->id)
                        ->exists();

                    if ($anotherActiveIdExists) {
                        throw ValidationException::withMessages([
                            'status' => 'Another active Digital ID already exists for this member.',
                        ]);
                    }
                }

                $digitalId->valid_until = $data['valid_until'] ?? null;

                if ($originalStatus !== $newStatus) {
                    $digitalId->status = $newStatus;
                    $this->rotateSecret($digitalId);
                }

                $digitalId->save();

                $this->auditService->logAudit([
                    'actorId' => $actor->id,
                    'action' => 'digital_id.updated',
                    'entity' => DigitalId::class,
                    'entityId' => $digitalId->id,
                    'ip' => $ip,
                    'metadata' => ['status' => $digitalId->status, 'valid_until' => $digitalId->valid_until?->toIso8601String()],
                ]);

                if ($originalStatus !== $newStatus) {
                    $this->auditService->logAudit([
                        'actorId' => $actor->id,
                        'action' => 'digital_id.'.match ($newStatus) {
                            'suspended' => 'suspended',
                            'revoked' => 'revoked',
                            default => 'reactivated',
                        },
                        'entity' => DigitalId::class,
                        'entityId' => $digitalId->id,
                        'ip' => $ip,
                        'metadata' => ['key_version' => $digitalId->key_version],
                    ]);
                }

                return $digitalId;
            });
        } catch (QueryException $exception) {
            if ($this->isActiveMemberConstraintViolation($exception)) {
                throw ValidationException::withMessages([
                    'status' => 'Another active Digital ID already exists for this member.',
                ]);
            }

            throw $exception;
        }
    }

    public function regenerateKey(DigitalId $digitalId, User $actor, ?string $ip): DigitalId
    {
        return DB::transaction(function () use ($digitalId, $actor, $ip): DigitalId {
            $digitalId = DigitalId::query()->lockForUpdate()->findOrFail($digitalId->id);

            if ($digitalId->status === 'revoked') {
                throw ValidationException::withMessages([
                    'digital_id' => 'A revoked Digital ID cannot have its key regenerated.',
                ]);
            }

            $this->rotateSecret($digitalId, true);
            $digitalId->save();

            $this->auditService->logAudit([
                'actorId' => $actor->id,
                'action' => 'digital_id.key_regenerated',
                'entity' => DigitalId::class,
                'entityId' => $digitalId->id,
                'ip' => $ip,
                'metadata' => ['key_version' => $digitalId->key_version],
            ]);

            return $digitalId;
        });
    }

    public function ensureSecret(DigitalId $digitalId, User $actor, ?string $ip): DigitalId
    {
        if (is_string($digitalId->secret_encrypted) && $digitalId->secret_encrypted !== '') {
            return $digitalId;
        }

        return DB::transaction(function () use ($digitalId, $actor, $ip): DigitalId {
            $digitalId = DigitalId::query()->lockForUpdate()->findOrFail($digitalId->id);

            if (! is_string($digitalId->secret_encrypted) || $digitalId->secret_encrypted === '') {
                $digitalId->secret_encrypted = $this->secrets->encrypt($this->secrets->generate());
                $digitalId->key_version = max(1, (int) $digitalId->key_version);
                $digitalId->token_version = (int) $digitalId->token_version + 1;
                $digitalId->save();

                $this->auditService->logAudit([
                    'actorId' => $actor->id,
                    'action' => 'digital_id.key_regenerated',
                    'entity' => DigitalId::class,
                    'entityId' => $digitalId->id,
                    'ip' => $ip,
                    'metadata' => ['key_version' => $digitalId->key_version, 'reason' => 'legacy_secret_missing'],
                ]);
            }

            return $digitalId;
        });
    }

    private function ensureEligible(Member $member, ?User $holder): void
    {
        if ($member->enrollment_status !== EnrollmentStatus::Active) {
            throw ValidationException::withMessages([
                'digital_id' => 'A Digital ID cannot be issued while enrollment or employment is inactive.',
            ]);
        }

        if (! is_string($member->photo_url) || ! Storage::disk('local')->exists($member->photo_url)) {
            throw ValidationException::withMessages([
                'digital_id' => 'Upload an institutional photo before issuing a Digital ID.',
            ]);
        }

        if ($holder && (! $holder->is_active || $holder->role !== $member->type->value)) {
            throw ValidationException::withMessages([
                'digital_id' => 'The member account must be active and match the institutional member type.',
            ]);
        }
    }

    private function rotateSecret(DigitalId $digitalId, bool $requireSecret = false): void
    {
        if ($requireSecret || (is_string($digitalId->secret_encrypted) && $digitalId->secret_encrypted !== '')) {
            $digitalId->secret_encrypted = $this->secrets->encrypt($this->secrets->generate());
            $digitalId->key_version = (int) $digitalId->key_version + 1;
        }

        $digitalId->token_version = (int) $digitalId->token_version + 1;
    }

    private function isActiveMemberConstraintViolation(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'digital_ids_one_active_per_member')
            || str_contains($message, 'digital_ids.member_id')
            || str_contains($message, 'active_member_id');
    }
}
