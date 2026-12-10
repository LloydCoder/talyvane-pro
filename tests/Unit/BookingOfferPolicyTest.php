<?php

declare(strict_types=1);

use Talyvane\Booking\BookingOfferPolicy;

return [
    'offer expiry must be between five minutes and seventy-two hours' => static function (): void {
        $policy = new BookingOfferPolicy();
        $now = new DateTimeImmutable('2026-12-10 12:00:00', new DateTimeZone('UTC'));
        foreach (['2026-12-10 12:04:59', '2026-12-13 12:00:01', 'not-a-date'] as $invalid) {
            try {
                $policy->assertExpiry($invalid, $now);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Invalid offer expiry was accepted: ' . $invalid);
        }
        foreach (['2026-12-10 12:05:00', '2026-12-13 12:00:00'] as $valid) {
            $policy->assertExpiry($valid, $now);
        }
    },
    'offer response accepts only accept or decline and requires a decline reason' => static function (): void {
        $policy = new BookingOfferPolicy();
        $policy->assertResponse('ACCEPT', null);
        $policy->assertResponse('DECLINE', 'SCHEDULE_UNAVAILABLE');
        foreach ([['DECLINE', null], ['DECLINE', ''], ['ACCEPT', 'REASON'], ['MAYBE', null]] as [$decision, $reason]) {
            try {
                $policy->assertResponse($decision, $reason);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Invalid offer response was accepted.');
        }
    },
];
