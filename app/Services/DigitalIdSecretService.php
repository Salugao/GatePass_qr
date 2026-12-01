<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

class DigitalIdSecretService
{
    public function generate(): string
    {
        return random_bytes(32);
    }

    public function encrypt(string $secret): string
    {
        if (strlen($secret) !== 32) {
            throw new InvalidArgumentException('Digital ID secrets must be 32 bytes.');
        }

        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($secret, 'aes-256-gcm', $this->encryptionKey(), OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        if (! is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('The Digital ID secret could not be encrypted.');
        }

        return 'gcm1:'.base64_encode($nonce.$tag.$ciphertext);
    }

    public function decrypt(string $encryptedSecret): string
    {
        if (! str_starts_with($encryptedSecret, 'gcm1:')) {
            throw new UnexpectedValueException('The Digital ID secret has an unsupported encryption format.');
        }

        $payload = base64_decode(substr($encryptedSecret, 5), true);

        if (! is_string($payload) || strlen($payload) < 29) {
            throw new UnexpectedValueException('The encrypted Digital ID secret is malformed.');
        }

        $nonce = substr($payload, 0, 12);
        $tag = substr($payload, 12, 16);
        $ciphertext = substr($payload, 28);
        // GCM authentication failure is returned as false and may also emit a PHP warning.
        set_error_handler(static fn (): bool => true, E_WARNING);

        try {
            $secret = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->encryptionKey(), OPENSSL_RAW_DATA, $nonce, $tag, '');
        } finally {
            restore_error_handler();
        }

        if (! is_string($secret) || strlen($secret) !== 32) {
            throw new UnexpectedValueException('The encrypted Digital ID secret could not be authenticated.');
        }

        return $secret;
    }

    private function encryptionKey(): string
    {
        $configuredKey = config('digital_id.encryption_key');
        $key = is_string($configuredKey) ? base64_decode($configuredKey, true) : false;

        if (! is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException('Set DIGITAL_ID_ENCRYPTION_KEY to a base64-encoded 32-byte key before issuing Digital IDs.');
        }

        return $key;
    }
}
