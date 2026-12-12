<?php

declare(strict_types=1);

use Talyvane\Jurisdiction\JurisdictionPolicyService;

return [
    'jurisdiction policy accepts only canonical exact-scope identifiers' => static function (): void {
        foreach (['NG', 'US-CA', 'GB-ENG', 'DE-BE'] as $code) {
            if (!JurisdictionPolicyService::validJurisdictionCode($code)) {
                throw new RuntimeException('A valid jurisdiction identifier was rejected: ' . $code);
            }
        }
        foreach (['ng', 'USA', 'US-CA-LA', 'US-ABCD', '*', 'US/CA', ''] as $code) {
            if (JurisdictionPolicyService::validJurisdictionCode($code)) {
                throw new RuntimeException('An invalid or non-canonical jurisdiction identifier was accepted: ' . $code);
            }
        }
    },
    'jurisdiction policy service codes are strict and bounded' => static function (): void {
        foreach (['COMPANIONSHIP', 'PROFILE_PUBLICATION', 'MEDIA_PUBLICATION', 'BOOKING', 'PAYMENTS', 'MEMBERSHIPS', 'ADVERTISING', 'COMMUNICATIONS', 'AGE_ASSURANCE', 'DATA_RETENTION'] as $code) {
            if (!JurisdictionPolicyService::validServiceCode($code)) {
                throw new RuntimeException('A valid service code was rejected: ' . $code);
            }
        }
        foreach (['booking', 'PAYMENTS/BOOKING', '*', 'A', 'UNREGISTERED_SERVICE', str_repeat('A', 50)] as $code) {
            if (JurisdictionPolicyService::validServiceCode($code)) {
                throw new RuntimeException('An invalid service code was accepted: ' . $code);
            }
        }
    },
];
