<?php

namespace App\Services;

use App\Models\DigitalId;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;

class QrTokenService
{
    public function __construct(private DigitalIdSecretService $secrets) {}

    public function generateToken(DigitalId $digitalId, ?DateTimeInterface $now = null): string
    {
        if (! is_string($digitalId->credential_uuid) || ! is_string($digitalId->secret_encrypted)) {
            throw new InvalidArgumentException('A Digital ID with an encrypted secret is required.');
        }

        $timestamp = ($now ?? now())->getTimestamp();

        if ($digitalId->status !== 'active' || ($digitalId->valid_until && $digitalId->valid_until->getTimestamp() <= $timestamp)) {
            throw new InvalidArgumentException('Only a current active Digital ID can generate a QR token.');
        }

        $timeStep = intdiv($timestamp, 30);
        $payload = [
            'idRef' => $digitalId->credential_uuid,
            'timeStep' => $timeStep,
            'HMAC' => $this->signature($digitalId->credential_uuid, $timeStep, $this->secrets->decrypt($digitalId->secret_encrypted)),
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function verifyToken(string $token, string $secret, DateTimeInterface $now): bool
    {
        if (strlen($secret) !== 32) {
            return false;
        }

        $payload = $this->parseToken($token);

        if ($payload === null) {
            return false;
        }

        $issuedAt = $payload['timeStep'] * 30;
        $nowTimestamp = $now->getTimestamp();
        $timeToLive = max(1, (int) config('digital_id.token_ttl_seconds', 43200));

        if ($nowTimestamp < $issuedAt || $nowTimestamp >= $issuedAt + $timeToLive) {
            return false;
        }

        return $this->verifySignature($token, $secret);
    }

    public function verifySignature(string $token, string $secret): bool
    {
        if (strlen($secret) !== 32) {
            return false;
        }

        $payload = $this->parseToken($token);
        if ($payload === null) {
            return false;
        }

        $expectedSignature = $this->signature($payload['idRef'], $payload['timeStep'], $secret);

        return hash_equals($expectedSignature, $payload['HMAC']);
    }

    /**
     * @return array{idRef: string, timeStep: int, HMAC: string}|null
     */
    public function parseToken(string $token): ?array
    {
        try {
            $payload = json_decode($token, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($payload)
            || count($payload) !== 3
            || ! is_string($payload['idRef'] ?? null)
            || ! is_int($payload['timeStep'] ?? null)
            || ! is_string($payload['HMAC'] ?? null)) {
            return null;
        }

        return [
            'idRef' => $payload['idRef'],
            'timeStep' => $payload['timeStep'],
            'HMAC' => $payload['HMAC'],
        ];
    }

    private function signature(string $idRef, int $timeStep, string $secret): string
    {
        $signature = hash_hmac('sha256', $idRef.'.'.$timeStep, $secret, true);

        return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}
