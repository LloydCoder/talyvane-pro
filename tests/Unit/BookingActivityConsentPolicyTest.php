<?php

declare(strict_types=1);

use Talyvane\Booking\BookingActivityConsentPolicy;

return [
    'activity consent is not inferred from a confirmed booking' => static function (): void {
        $policy = new BookingActivityConsentPolicy(['DINNER_COMPANIONSHIP']);
        if ($policy->bookingImpliesConsent() !== false) {
            throw new RuntimeException('Booking confirmation must never imply activity consent.');
        }
    },
    'activity-code catalog exposes only explicitly configured codes and remains empty by default' => static function (): void {
        $configured = new BookingActivityConsentPolicy(['DINNER_COMPANIONSHIP', 'EVENT_ATTENDANCE']);
        $empty = new BookingActivityConsentPolicy([]);
        if ($configured->allowedActivities() !== ['DINNER_COMPANIONSHIP', 'EVENT_ATTENDANCE']
            || $empty->allowedActivities() !== []) {
            throw new RuntimeException('Only explicitly configured activity codes may be exposed to participant interfaces.');
        }
    },
    'activity consent requires confirmed booking and an actual participant' => static function (): void {
        $policy = new BookingActivityConsentPolicy(['DINNER_COMPANIONSHIP']);
        foreach ([['ACCEPTED', true], ['CONFIRMED', false]] as [$state, $participant]) {
            try {
                $policy->assertGrantAllowed($state, $participant, 'DINNER_COMPANIONSHIP', 'v1');
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Consent grant must require confirmed booking and participant identity.');
        }
    },
    'activity consent accepts only configured activity codes and explicit policy versions' => static function (): void {
        $policy = new BookingActivityConsentPolicy(['DINNER_COMPANIONSHIP']);
        foreach ([['UNLISTED_ACTIVITY', 'v1'], ['DINNER_COMPANIONSHIP', '']] as [$activity, $version]) {
            try {
                $policy->assertGrantAllowed('CONFIRMED', true, $activity, $version);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Unapproved activity or missing policy version must be rejected.');
        }
    },
    'activity consent withdrawal belongs to the granting participant and is not reversible by booking state' => static function (): void {
        $policy = new BookingActivityConsentPolicy(['DINNER_COMPANIONSHIP']);
        try {
            $policy->assertWithdrawalAllowed(false, 'GRANTED');
        } catch (DomainException) {
            // A different participant cannot withdraw this consent.
        }
        if (!$policy->canWithdraw(true, 'GRANTED') || $policy->canWithdraw(true, 'WITHDRAWN')) {
            throw new RuntimeException('Only the granting participant can withdraw an active consent.');
        }
    },

    'activity consent policy rejects malformed configured activity identifiers' => static function (): void {
        try {
            new BookingActivityConsentPolicy(['DINNER;DROP_TABLE']);
        } catch (DomainException) {
            return;
        }
        throw new RuntimeException('Malformed activity identifiers must not enter the allow-list.');
    },
];
