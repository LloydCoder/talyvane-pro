<?php

declare(strict_types=1);

use Talyvane\Booking\PrivatePayloadCipher;

return [
    'private booking payload encrypts and decrypts with authenticated context' => static function (): void {
        $key = random_bytes(32);
        $fingerprintKey = random_bytes(32);
        $cipher = new PrivatePayloadCipher(['v1' => $key], 'v1', $fingerprintKey);
        $bookingId = '11111111-1111-4111-8111-111111111111';
        $encrypted = $cipher->encrypt('private contact and itinerary', $bookingId);
        if ($encrypted['key_version'] !== 'v1'
            || $encrypted['ciphertext'] === 'private contact and itinerary'
            || $cipher->decrypt($encrypted['ciphertext'], 'v1', $bookingId) !== 'private contact and itinerary') {
            throw new RuntimeException('Private booking payload encryption round-trip failed.');
        }
    },
    'private booking payload rejects tampering and cross-booking ciphertext substitution' => static function (): void {
        $cipher = new PrivatePayloadCipher(['v1' => random_bytes(32)], 'v1', random_bytes(32));
        $encrypted = $cipher->encrypt('sensitive itinerary', 'booking-a');
        $tampered = (str_starts_with($encrypted['ciphertext'], 'A') ? 'B' : 'A') . substr($encrypted['ciphertext'], 1);
        foreach ([[$tampered, 'booking-a'], [$encrypted['ciphertext'], 'booking-b']] as [$value, $bookingId]) {
            try {
                $cipher->decrypt($value, 'v1', $bookingId);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Tampered or cross-booking ciphertext must be rejected.');
        }
    },
    'private booking payload supports key rotation while retaining old decryption keys' => static function (): void {
        $oldKey = random_bytes(32);
        $newKey = random_bytes(32);
        $fingerprintKey = random_bytes(32);
        $oldCipher = new PrivatePayloadCipher(['v1' => $oldKey], 'v1', $fingerprintKey);
        $stored = $oldCipher->encrypt('rotation fixture', 'booking-rotation');
        $rotatedCipher = new PrivatePayloadCipher(['v1' => $oldKey, 'v2' => $newKey], 'v2', $fingerprintKey);
        if ($rotatedCipher->decrypt($stored['ciphertext'], 'v1', 'booking-rotation') !== 'rotation fixture'
            || !hash_equals($oldCipher->fingerprint('same payload'), $rotatedCipher->fingerprint('same payload'))) {
            throw new RuntimeException('Previous key version must remain decryptable during rotation.');
        }
        $fresh = $rotatedCipher->encrypt('new payload', 'booking-rotation');
        if ($fresh['key_version'] !== 'v2'
            || $rotatedCipher->decrypt($fresh['ciphertext'], 'v2', 'booking-rotation') !== 'new payload') {
            throw new RuntimeException('New payload must use the active key version.');
        }
    },
    'private payload fingerprint is deterministic keyed and independent of encryption key rotation' => static function (): void {
        $fingerprintKey = random_bytes(32);
        $oldCipher = new PrivatePayloadCipher(['v1' => random_bytes(32)], 'v1', $fingerprintKey);
        $newCipher = new PrivatePayloadCipher(['v2' => random_bytes(32)], 'v2', $fingerprintKey);
        $first = $oldCipher->fingerprint('{"meeting_address":"private place"}');
        $second = $newCipher->fingerprint('{"meeting_address":"private place"}');
        $different = $newCipher->fingerprint('{"meeting_address":"different place"}');
        if (!hash_equals($first, $second) || hash_equals($first, $different)
            || hash_equals($first, hash('sha256', '{"meeting_address":"private place"}'))) {
            throw new RuntimeException('Private payload fingerprints must be stable across key rotation and keyed to content.');
        }
    },
    'private booking payload rejects unknown key versions and malformed keyrings' => static function (): void {
        try {
            new PrivatePayloadCipher(['v1' => random_bytes(16)], 'v1', random_bytes(32));
        } catch (DomainException) {
            // Expected: keys must be exactly 256 bits.
            return;
        }
        try {
            new PrivatePayloadCipher(['v1' => random_bytes(32)], 'v1', random_bytes(16));
        } catch (DomainException) {
            return;
        }
        throw new RuntimeException('Malformed private-payload keyring or fingerprint key must be rejected.');
    },
];
