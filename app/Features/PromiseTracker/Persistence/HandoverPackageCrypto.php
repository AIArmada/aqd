<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use InvalidArgumentException;

final readonly class HandoverPackageCrypto
{
    private const int ITERATIONS = 210_000;

    private const int KEY_BYTES = 32;

    private const int SALT_BYTES = 16;

    private const int IV_BYTES = 12;

    private const string CIPHER = 'aes-256-gcm';

    public function encrypt(string $plaintext, string $passphrase): string
    {
        $salt = random_bytes(self::SALT_BYTES);
        $iv = random_bytes(self::IV_BYTES);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, self::ITERATIONS, self::KEY_BYTES, true);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new InvalidArgumentException('The handover package could not be encrypted.');
        }

        return json_encode([
            'format' => 'ipromise-handover',
            'version' => 1,
            'kdf' => 'pbkdf2-sha256',
            'iterations' => self::ITERATIONS,
            'salt' => base64_encode($salt),
            'nonce' => base64_encode($iv),
            'ciphertext' => base64_encode($ciphertext),
            'tag' => base64_encode($tag),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public function decrypt(string $package, string $passphrase): array
    {
        $decoded = json_decode($package, true);
        if (! is_array($decoded)
            || ($decoded['format'] ?? null) !== 'ipromise-handover'
            || ($decoded['version'] ?? null) !== 1
            || ($decoded['kdf'] ?? null) !== 'pbkdf2-sha256'
            || ! is_string($decoded['salt'] ?? null)
            || ! is_string($decoded['nonce'] ?? null)
            || ! is_string($decoded['ciphertext'] ?? null)
            || ! is_string($decoded['tag'] ?? null)
            || ! is_int($decoded['iterations'] ?? null)
            || $decoded['iterations'] < 1000
            || $decoded['iterations'] > 2_000_000) {
            throw new InvalidArgumentException('This is not a valid iPromise handover package.');
        }

        $salt = base64_decode($decoded['salt'], true);
        $iv = base64_decode($decoded['nonce'], true);
        $ciphertext = base64_decode($decoded['ciphertext'], true);
        $tag = base64_decode($decoded['tag'], true);
        if ($salt === false || $iv === false || $ciphertext === false || $tag === false) {
            throw new InvalidArgumentException('This handover package is corrupted.');
        }

        $key = hash_pbkdf2('sha256', $passphrase, $salt, $decoded['iterations'], self::KEY_BYTES, true);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new InvalidArgumentException('The passphrase does not unlock this handover package.');
        }

        $payload = json_decode($plaintext, true);
        if (! is_array($payload)) {
            throw new InvalidArgumentException('This handover package is corrupted.');
        }

        return $payload;
    }
}
