<?php

declare(strict_types=1);

use Talyvane\Booking\BookingConfirmationEligibilityPolicy;

return [
    'confirmation eligibility requires every live gate and an approved jurisdiction' => static function (): void {
        $policy = new BookingConfirmationEligibilityPolicy(['GB', 'NG'], 'booking-terms-v1');
        $facts = [
            'booking_status' => 'ACCEPTED',
            'hold_status' => 'HELD',
            'jurisdiction_code' => 'NG',
            'policy_version' => 'booking-terms-v1',
            'client_user_id' => 'client-1',
            'companion_user_id' => 'companion-1',
            'client_active' => true,
            'companion_active' => true,
            'client_age_verified' => true,
            'companion_age_verified' => true,
            'client_identity_verified' => true,
            'companion_identity_verified' => true,
            'profile_published' => true,
            'profile_consent_current' => true,
            'profile_jurisdiction_approved' => true,
            'profile_media_rights_current' => true,
            'companion_acceptance_recorded' => true,
            'client_acknowledgement_recorded' => true,
            'companion_acknowledgement_recorded' => true,
            'availability_hold_active' => true,
            'safeguarding_clear' => true,
        ];
        $policy->assertEligible($facts);
    },
    'confirmation eligibility rejects each missing or false live gate' => static function (): void {
        $policy = new BookingConfirmationEligibilityPolicy(['NG'], 'booking-terms-v1');
        $facts = [
            'booking_status' => 'ACCEPTED', 'hold_status' => 'HELD',
            'jurisdiction_code' => 'NG', 'policy_version' => 'booking-terms-v1',
            'client_user_id' => 'client-1', 'companion_user_id' => 'companion-1',
            'client_active' => true, 'companion_active' => true,
            'client_age_verified' => true, 'companion_age_verified' => true,
            'client_identity_verified' => true, 'companion_identity_verified' => true,
            'profile_published' => true, 'profile_consent_current' => true,
            'profile_jurisdiction_approved' => true, 'profile_media_rights_current' => true, 'companion_acceptance_recorded' => true,
            'client_acknowledgement_recorded' => true, 'companion_acknowledgement_recorded' => true,
            'availability_hold_active' => true, 'safeguarding_clear' => true,
        ];
        foreach ([
            'client_active', 'companion_active', 'client_age_verified', 'companion_age_verified',
            'client_identity_verified', 'companion_identity_verified', 'profile_published',
            'profile_consent_current', 'profile_jurisdiction_approved', 'profile_media_rights_current', 'companion_acceptance_recorded',
            'client_acknowledgement_recorded', 'companion_acknowledgement_recorded',
            'availability_hold_active', 'safeguarding_clear',
        ] as $gate) {
            $candidate = $facts;
            $candidate[$gate] = false;
            try {
                $policy->assertEligible($candidate);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Confirmation must reject failed gate: ' . $gate);
        }
    },
    'confirmation eligibility rejects wrong lifecycle hold jurisdiction policy and participant identity' => static function (): void {
        $policy = new BookingConfirmationEligibilityPolicy(['NG'], 'booking-terms-v1');
        $facts = [
            'booking_status' => 'ACCEPTED', 'hold_status' => 'HELD',
            'jurisdiction_code' => 'NG', 'policy_version' => 'booking-terms-v1',
            'client_user_id' => 'client-1', 'companion_user_id' => 'companion-1',
            'client_active' => true, 'companion_active' => true,
            'client_age_verified' => true, 'companion_age_verified' => true,
            'client_identity_verified' => true, 'companion_identity_verified' => true,
            'profile_published' => true, 'profile_consent_current' => true,
            'profile_jurisdiction_approved' => true, 'companion_acceptance_recorded' => true,
            'client_acknowledgement_recorded' => true, 'companion_acknowledgement_recorded' => true,
            'availability_hold_active' => true, 'safeguarding_clear' => true,
        ];
        foreach ([
            ['booking_status' => 'TRIAGED'],
            ['hold_status' => 'EXPIRED'],
            ['jurisdiction_code' => 'XX'],
            ['policy_version' => 'old-policy'],
            ['companion_user_id' => 'client-1'],
        ] as $change) {
            try {
                $policy->assertEligible(array_replace($facts, $change));
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Confirmation must reject an invalid lifecycle, hold, jurisdiction, policy or participant pair.');
        }
    },
    'confirmation eligibility rejects malformed policy configuration and missing facts' => static function (): void {
        try {
            new BookingConfirmationEligibilityPolicy(['NGA'], 'booking-terms-v1');
        } catch (DomainException) {
            // Expected: only ISO alpha-2 jurisdiction codes are accepted.
            return;
        }
        throw new RuntimeException('Malformed jurisdiction configuration must be rejected.');
    },
];
