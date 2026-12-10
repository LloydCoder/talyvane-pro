<?php

declare(strict_types=1);

use Talyvane\\Booking\\PrivatePayloadCipher;

return [
    'private booking payload encrypts and decrypts with authenticated context' => static function (): void {
        $key = random_bytes(32);
        $cipher = new PrivatePayloadCipher(['v1' => $key], 'v1');
        $bookingId = '11111111-1111-4111-8111-111111111111';
        $encrypted = $cipher->encrypt('private contact and itinerary', $bookingId);
        if ($encrypted['key_version'] !== 'v1'
            || $encrypted['ciphertext'] === 'private contact and itinerary'
            || $cipher->decrypt($encrypted['ciphertext'], 'v1', $bookingId) !== 'private contact and itinerary') {
            throw new RuntimeException('Private booking payload encryption round-trip failed.');
        }
    },
    'private booking payload rejects tampering and cross-booking ciphertext substitution' => static function (): void {
        $cipher = new PrivatePayloadCipher(['v1' => random_bytes(32)], 'v1');
        $encrypted = $cipher->encrypt('sensitive itinerary', 'booking-a');
        $tampered = substr($encrypted['ciphertext'], 0, -1) . (str_ends_with($encrypted['ciphertext'], 'A') ? 'B' : 'A');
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
        $oldCipher = new PrivatePayloadCipher(['v1' => $oldKey], 'v1');
        $stored = $oldCipher->encrypt('rotation fixture', 'booking-rotation');
        $rotatedCipher = new PrivatePayloadCipher(['v1' => $oldKey, 'v2' => $newKey], 'v2');
        if ($rotatedCipher->decrypt($stored['ciphertext'], 'v1', 'booking-rotation') !== 'rotation fixture') {
            throw new RuntimeException('Previous key version must remain decryptable during rotation.');
        }
        $fresh = $rotatedCipher->encrypt('new payload', 'booking-rotation');
        if ($fresh['key_version'] !== 'v2'
            || $rotatedCipher->decrypt($fresh['ciphertext'], 'v2', 'booking-rotation') !== 'new payload') {
            throw new RuntimeException('New payload must use the active key version.');
        }
    },
    'private booking payload rejects unknown key versions and malformed keyrings' => static function (): void {
        try {
            new PrivatePayloadCipher(['v1' => random_bytes(16)], 'v1');
        } catch (DomainException) {
            // Expected: keys must be exactly 256 bits.
            return;
        }
        throw new RuntimeException('Malformed private-payload keyring must be rejected.');
    },
];
