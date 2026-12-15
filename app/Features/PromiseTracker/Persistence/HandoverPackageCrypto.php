<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Persistence;

use InvalidArgumentException;

final readonly class HandoverPackageCrypto
{
    private const int ITERATIONS = 600_000;

    private const int MIN_ITERATIONS = 100_000;

    private const int MAX_ITERATIONS = 1_000_000;

    private const int KEY_BYTES = 32;

    private const int SALT_BYTES = 16;

    private const int IV_BYTES = 12;

    private const int TAG_BYTES = 16;

    private const int MAX_PACKAGE_BYTES = 25_000_000;

    private const int MAX_CIPHERTEXT_BYTES = 18_000_000;

    private const int MIN_PASSPHRASE_BYTES = 12;

    private const int MAX_PASSPHRASE_BYTES = 1_024;

    private const string CIPHER = 'aes-256-gcm';

    /** @var list<string> */
    private const array ENVELOPE_KEYS = ['format', 'version', 'kdf', 'iterations', 'salt', 'nonce', 'ciphertext', 'tag'];

    public function encrypt(string $plaintext, string $passphrase): string
    {
        $this->assertPassphrase($passphrase);
        if ($plaintext === '' || strlen($plaintext) > self::MAX_CIPHERTEXT_BYTES) {
            throw new InvalidArgumentException('This handover package payload is out of bounds.');
        }

        $salt = random_bytes(self::SALT_BYTES);
        $iv = random_bytes(self::IV_BYTES);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, self::ITERATIONS, self::KEY_BYTES, true);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_BYTES);
        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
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
        $this->assertPassphrase($passphrase);
        if ($package === '' || strlen($package) > self::MAX_PACKAGE_BYTES) {
            throw new InvalidArgumentException('This handover package is too large.');
        }

        $decoded = json_decode($package, true);
        $expectedKeys = self::ENVELOPE_KEYS;
        sort($expectedKeys);
        $actualKeys = is_array($decoded) ? array_keys($decoded) : [];
        sort($actualKeys);
        if (! is_array($decoded) || $actualKeys !== $expectedKeys) {
            throw new InvalidArgumentException('This is not a valid iPromise handover package.');
        }

        if (($decoded['format'] ?? null) !== 'ipromise-handover'
            || ($decoded['version'] ?? null) !== 1
            || ($decoded['kdf'] ?? null) !== 'pbkdf2-sha256'
            || ! is_string($decoded['salt'] ?? null)
            || ! is_string($decoded['nonce'] ?? null)
            || ! is_string($decoded['ciphertext'] ?? null)
            || ! is_string($decoded['tag'] ?? null)
            || ! is_int($decoded['iterations'] ?? null)
            || $decoded['iterations'] < self::MIN_ITERATIONS
            || $decoded['iterations'] > self::MAX_ITERATIONS) {
            throw new InvalidArgumentException('This is not a valid iPromise handover package.');
        }

        $salt = $this->decodeCanonicalBase64($decoded['salt']);
        $iv = $this->decodeCanonicalBase64($decoded['nonce']);
        $ciphertext = $this->decodeCanonicalBase64($decoded['ciphertext']);
        $tag = $this->decodeCanonicalBase64($decoded['tag']);

        if ($salt === null || strlen($salt) !== self::SALT_BYTES
            || $iv === null || strlen($iv) !== self::IV_BYTES
            || $ciphertext === null || $ciphertext === '' || strlen($ciphertext) > self::MAX_CIPHERTEXT_BYTES
            || $tag === null || strlen($tag) !== self::TAG_BYTES) {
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

    private function decodeCanonicalBase64(string $value): ?string
    {
        $decoded = base64_decode($value, true);
        if ($decoded === false || base64_encode($decoded) !== $value) {
            return null;
        }

        return $decoded;
    }

    private function assertPassphrase(string $passphrase): void
    {
        $length = strlen($passphrase);
        if ($length < self::MIN_PASSPHRASE_BYTES || $length > self::MAX_PASSPHRASE_BYTES) {
            throw new InvalidArgumentException('The handover package passphrase is out of bounds.');
        }
    }
}
