<?php

declare(strict_types=1);

use Talyvane\Payments\PaymentPayloadCipher;

return [
    'payment payload encryption is bound to booking record and purpose' => static function (): void {
        $cipher = new PaymentPayloadCipher(['v1' => random_bytes(32)], 'v1');
        $stored = $cipher->encrypt('private payment instruction text', 'booking-1', 'instruction-1', 'instruction');
        if ($cipher->decrypt($stored['ciphertext'], 'v1', 'booking-1', 'instruction-1', 'instruction') !== 'private payment instruction text') {
            throw new RuntimeException('Payment payload did not round-trip.');
        }
        foreach ([
            ['booking-2', 'instruction-1', 'instruction'],
            ['booking-1', 'instruction-2', 'instruction'],
            ['booking-1', 'instruction-1', 'receipt'],
        ] as [$bookingId, $recordId, $purpose]) {
            try {
                $cipher->decrypt($stored['ciphertext'], 'v1', $bookingId, $recordId, $purpose);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Cross-booking, cross-record or cross-purpose ciphertext substitution was accepted.');
        }
    },
    'payment payload encryption supports old key decryption during rotation' => static function (): void {
        $old = random_bytes(32);
        $new = random_bytes(32);
        $oldCipher = new PaymentPayloadCipher(['v1' => $old], 'v1');
        $stored = $oldCipher->encrypt('private receipt reference', 'booking-1', 'receipt-1', 'receipt');
        $rotated = new PaymentPayloadCipher(['v1' => $old, 'v2' => $new], 'v2');
        if ($rotated->decrypt($stored['ciphertext'], 'v1', 'booking-1', 'receipt-1', 'receipt') !== 'private receipt reference') {
            throw new RuntimeException('Previous payment payload key must remain decryptable during rotation.');
        }
        $fresh = $rotated->encrypt('new private reference', 'booking-1', 'receipt-2', 'receipt');
        if ($fresh['key_version'] !== 'v2'
            || $rotated->decrypt($fresh['ciphertext'], 'v2', 'booking-1', 'receipt-2', 'receipt') !== 'new private reference') {
            throw new RuntimeException('New payment payloads must use the active key version.');
        }
    },
];
