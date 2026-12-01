<?php

use App\Models\DigitalId;
use App\Services\DigitalIdSecretService;
use App\Services\QrTokenService;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['digital_id.encryption_key' => base64_encode(str_repeat('q', 32))]);
});

it('generates a verifiable payload for the current 30-second step', function () {
    $now = new DateTimeImmutable('2026-11-19T12:00:15+00:00');
    $secret = str_repeat('s', 32);
    $idRef = '00000000-0000-4000-8000-000000000001';
    $digitalId = new DigitalId([
        'credential_uuid' => $idRef,
        'status' => 'active',
        'secret_encrypted' => app(DigitalIdSecretService::class)->encrypt($secret),
    ]);

    $token = app(QrTokenService::class)->generateToken($digitalId, $now);
    $payload = json_decode($token, true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($payload))->toBe(['idRef', 'timeStep', 'HMAC'])
        ->and($payload['idRef'])->toBe($idRef)
        ->and($payload['timeStep'])->toBe(intdiv($now->getTimestamp(), 30))
        ->and($payload['HMAC'])->toBe('as3MUveGzYH4XqG4zGv5MSdIer6ETQ5c8D1dB0UVQaE')
        ->and(app(QrTokenService::class)->verifyToken($token, $secret, $now))->toBeTrue();
});

it('keeps a token valid during its 12-hour window and rejects it after expiry', function () {
    $issueTime = new DateTimeImmutable('2026-11-19T12:00:00+00:00');
    $secret = random_bytes(32);
    $digitalId = new DigitalId([
        'credential_uuid' => (string) Str::uuid(),
        'status' => 'active',
        'secret_encrypted' => app(DigitalIdSecretService::class)->encrypt($secret),
    ]);
    $token = app(QrTokenService::class)->generateToken($digitalId, $issueTime);

    $tokens = app(QrTokenService::class);
    expect($tokens->verifyToken(
        $token,
        $secret,
        new DateTimeImmutable('2026-11-19T23:59:59+00:00'),
    ))->toBeTrue()
        ->and($tokens->verifyToken(
            $token,
            $secret,
            new DateTimeImmutable('2026-11-20T00:00:00+00:00'),
        ))->toBeFalse();
});

it('rejects tampered payload fields and malformed tokens', function () {
    $now = new DateTimeImmutable('2026-11-19T12:00:15+00:00');
    $secret = random_bytes(32);
    $digitalId = new DigitalId([
        'credential_uuid' => (string) Str::uuid(),
        'status' => 'active',
        'secret_encrypted' => app(DigitalIdSecretService::class)->encrypt($secret),
    ]);
    $payload = json_decode(app(QrTokenService::class)->generateToken($digitalId, $now), true, flags: JSON_THROW_ON_ERROR);
    $payload['timeStep']++;
    $tamperedPayload = json_encode($payload, JSON_THROW_ON_ERROR);
    $payload['timeStep']--;
    $payload['idRef'] = (string) Str::uuid();
    $tamperedReference = json_encode($payload, JSON_THROW_ON_ERROR);

    expect(app(QrTokenService::class)->verifyToken($tamperedPayload, $secret, $now))->toBeFalse()
        ->and(app(QrTokenService::class)->verifyToken($tamperedReference, $secret, $now))->toBeFalse()
        ->and(app(QrTokenService::class)->verifyToken('not-json', $secret, $now))->toBeFalse();
});

it('rejects an encrypted secret whose authentication tag has been changed', function () {
    $secrets = app(DigitalIdSecretService::class);
    $encrypted = $secrets->encrypt(random_bytes(32));
    $encrypted[strlen($encrypted) - 2] = $encrypted[strlen($encrypted) - 2] === 'A' ? 'B' : 'A';

    expect(fn () => $secrets->decrypt($encrypted))
        ->toThrow(UnexpectedValueException::class, 'could not be authenticated');
});
