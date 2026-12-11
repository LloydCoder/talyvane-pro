<?php

declare(strict_types=1);

use Talyvane\Globalization\InternationalPhoneNumberNormalizer;

return [
    'normalizes explicit international numbers to E.164' => static function (): void {
        $normalizer = new InternationalPhoneNumberNormalizer();
        if ($normalizer->normalize('+1 415 555 2671') !== '+14155552671') {
            throw new RuntimeException('An explicitly international valid phone number must normalize to E.164.');
        }
    },
    'normalizes national numbers only with an explicit region' => static function (): void {
        $normalizer = new InternationalPhoneNumberNormalizer();
        if ($normalizer->normalize('020 7031 3000', 'GB') !== '+442070313000') {
            throw new RuntimeException('A valid national number must normalize using the explicitly selected region.');
        }
        if ($normalizer->normalize('020 7031 3000') !== null) {
            throw new RuntimeException('A national number must not be interpreted without an explicit region.');
        }
    },
    'rejects invalid numbers and unknown regions' => static function (): void {
        $normalizer = new InternationalPhoneNumberNormalizer();
        foreach ([['not a phone', 'US'], ['123', 'US'], ['+14155552671', 'ZZ']] as [$input, $region]) {
            if ($normalizer->normalize($input, $region) !== null) {
                throw new RuntimeException('Invalid phone input or region was accepted.');
            }
        }
    },
    'rejects a number that conflicts with the explicitly selected region' => static function (): void {
        $normalizer = new InternationalPhoneNumberNormalizer();
        if ($normalizer->normalize('+14155552671', 'GB') !== null) {
            throw new RuntimeException('A phone number from another country must not silently override the selected region.');
        }
    },
];
