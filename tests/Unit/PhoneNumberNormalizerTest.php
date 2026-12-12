<?php

declare(strict_types=1);

use Talyvane\Jurisdiction\PhoneNumberNormalizer;

return [
    'phone normalization accepts explicit E.164 syntax for the selected calling code' => static function (): void {
        $normalizer = new PhoneNumberNormalizer();
        if ($normalizer->normalizeInternational('+234 803-123-4567', '234') !== '+2348031234567'
            || $normalizer->normalizeInternational('+1 (202) 555-0100', '1') !== '+12025550100') {
            throw new RuntimeException('Valid E.164-formatted input was not normalized.');
        }
    },
    'phone normalization rejects national-only numbers mismatched prefixes and invalid syntax' => static function (): void {
        $normalizer = new PhoneNumberNormalizer();
        foreach ([['08031234567', '234'], ['+441234567890', '234'], ['+234123', '234'], ['+234123456789012345', '234'], ['+234 80A1234567', '234'], ['+2348031234567 ext 2', '234'], ['+2348031234\\n567', '234']] as [$number, $callingCode]) {
            try {
                $normalizer->normalizeInternational($number, $callingCode);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Invalid or mismatched phone input was accepted: ' . $number);
        }
    },
];
