<?php

declare(strict_types=1);

namespace Talyvane\Payments;

use DomainException;

final class PaymentPayloadCipher
{
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    private const KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;

    /** @param array<string, string> $keyring Binary 32-byte keys keyed by version. */
    public function __construct(
        private readonly array $keyring,
        private readonly string $activeKeyVersion,
    ) {
        if (!extension_loaded('sodium') || !function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
            || !isset($keyring[$activeKeyVersion]) || strlen($keyring[$activeKeyVersion]) !== self::KEY_BYTES
            || preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $activeKeyVersion) !== 1) {
            throw new DomainException('Payment payload encryption is not configured.');
        }
        foreach ($keyring as $version => $key) {
            if (!is_string($version) || preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $version) !== 1
                || !is_string($key) || strlen($key) !== self::KEY_BYTES) {
                throw new DomainException('Payment payload keyring is invalid.');
            }
        }
    }

    /** @return array{ciphertext:string,key_version:string} */
    public function encrypt(string $plaintext, string $bookingId, string $recordId, string $purpose): array
    {
        self::assertContext($bookingId, $recordId, $purpose);
        if ($plaintext === '' || strlen($plaintext) > 12000) {
            throw new DomainException('Payment payload is invalid.');
        }
        $nonce = random_bytes(self::NONCE_BYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            self::associatedData($bookingId, $recordId, $purpose),
            $nonce,
            $this->keyring[$this->activeKeyVersion]
        );
        return [
            'ciphertext' => rtrim(strtr(base64_encode($nonce . $ciphertext), '+/', '-_'), '='),
            'key_version' => $this->activeKeyVersion,
        ];
    }

    public function decrypt(string $ciphertext, string $keyVersion, string $bookingId, string $recordId, string $purpose): string
    {
        self::assertContext($bookingId, $recordId, $purpose);
        if (!isset($this->keyring[$keyVersion])) {
            throw new DomainException('Payment payload cannot be decrypted.');
        }
        if ($ciphertext === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $ciphertext) !== 1) {
            throw new DomainException('Payment payload cannot be decrypted.');
        }
        $packed = base64_decode(strtr($ciphertext, '-_', '+/') . str_repeat('=', (4 - strlen($ciphertext) % 4) % 4), true);
        if (!is_string($packed) || strlen($packed) <= self::NONCE_BYTES) {
            throw new DomainException('Payment payload cannot be decrypted.');
        }
        $nonce = substr($packed, 0, self::NONCE_BYTES);
        $encrypted = substr($packed, self::NONCE_BYTES);
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $encrypted,
            self::associatedData($bookingId, $recordId, $purpose),
            $nonce,
            $this->keyring[$keyVersion]
        );
        if (!is_string($plaintext)) {
            throw new DomainException('Payment payload cannot be decrypted.');
        }
        return $plaintext;
    }

    public function activeKeyVersion(): string
    {
        return $this->activeKeyVersion;
    }

    private static function assertContext(string $bookingId, string $recordId, string $purpose): void
    {
        if ($bookingId === '' || strlen($bookingId) > 64 || $recordId === '' || strlen($recordId) > 64
            || !in_array($purpose, ['instruction', 'receipt'], true)) {
            throw new DomainException('Payment payload context is invalid.');
        }
    }

    private static function associatedData(string $bookingId, string $recordId, string $purpose): string
    {
        return 'talyvane.payment.private-payload.v1|' . $purpose . '|' . $bookingId . '|' . $recordId;
    }
}
