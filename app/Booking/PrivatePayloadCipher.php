<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;

/**
 * Versioned authenticated encryption for booking contact and itinerary payloads.
 *
 * Keys are supplied by deployment secret management, never stored in MySQL or
 * committed to the repository. Keep old key versions available for decryption
 * until every ciphertext using them has been rotated or lawfully erased.
 */
final class PrivatePayloadCipher
{
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    private const KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;

    /** @param array<string, string> $keyring Binary 32-byte keys keyed by version ID. */
    public function __construct(
        private readonly array $keyring,
        private readonly string $activeKeyVersion,
    ) {
        if (!extension_loaded('sodium') || !function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            throw new DomainException('Authenticated encryption support is unavailable.');
        }
        if (!preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $activeKeyVersion)
            || !isset($keyring[$activeKeyVersion])) {
            throw new DomainException('Active private-payload key version is not configured.');
        }
        foreach ($keyring as $version => $key) {
            if (!is_string($version) || preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $version) !== 1
                || !is_string($key) || strlen($key) !== self::KEY_BYTES) {
                throw new DomainException('Private-payload keyring configuration is invalid.');
            }
        }
    }

    /** @return array{ciphertext:string,key_version:string} */
    public function encrypt(string $plaintext, string $bookingId): array
    {
        if ($bookingId === '' || strlen($bookingId) > 64 || $plaintext === '') {
            throw new DomainException('Private booking payload is invalid.');
        }
        $nonce = random_bytes(self::NONCE_BYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            self::associatedData($bookingId),
            $nonce,
            $this->keyring[$this->activeKeyVersion]
        );

        return [
            'ciphertext' => self::base64UrlEncode($nonce . $ciphertext),
            'key_version' => $this->activeKeyVersion,
        ];
    }

    public function fingerprint(string $plaintext): string
    {
        $fingerprintKey = sodium_crypto_generichash(
            'talyvane.booking.idempotency-fingerprint.v1',
            $this->keyring[$this->activeKeyVersion],
            self::KEY_BYTES
        );
        return hash_hmac('sha256', $plaintext, $fingerprintKey);
    }

    public function decrypt(string $ciphertext, string $keyVersion, string $bookingId): string
    {
        if ($bookingId === '' || strlen($bookingId) > 64 || !isset($this->keyring[$keyVersion])) {
            throw new DomainException('Private booking payload cannot be decrypted.');
        }
        $packed = self::base64UrlDecode($ciphertext);
        if ($packed === null || strlen($packed) <= self::NONCE_BYTES) {
            throw new DomainException('Private booking payload cannot be decrypted.');
        }
        $nonce = substr($packed, 0, self::NONCE_BYTES);
        $encrypted = substr($packed, self::NONCE_BYTES);
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $encrypted,
            self::associatedData($bookingId),
            $nonce,
            $this->keyring[$keyVersion]
        );
        if (!is_string($plaintext)) {
            throw new DomainException('Private booking payload cannot be decrypted.');
        }
        return $plaintext;
    }

    private static function associatedData(string $bookingId): string
    {
        return 'talyvane.booking.private-payload.v1|' . $bookingId;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        return is_string($decoded) ? $decoded : null;
    }
}
