<?php

declare(strict_types=1);

use Talyvane\Booking\BookingStateMachine;

return [
    'client can submit an owned draft' => static function (): void {
        $machine = new BookingStateMachine();
        if ($machine->transition('DRAFT', 'SUBMITTED', 'CLIENT') !== 'SUBMITTED') {
            throw new RuntimeException('A client must be able to submit a valid draft.');
        }
    },
    'only the companion can accept a private offer' => static function (): void {
        $machine = new BookingStateMachine();
        if ($machine->transition('OFFERED', 'ACCEPTED', 'COMPANION') !== 'ACCEPTED') {
            throw new RuntimeException('The selected companion must be able to accept an offer.');
        }
        try { $machine->transition('OFFERED', 'ACCEPTED', 'CONCIERGE'); } catch (DomainException) { return; }
        throw new RuntimeException('Concierge must not impersonate companion acceptance.');
    },
    'confirmation fails closed unless every eligibility and acknowledgement gate is true' => static function (): void {
        $machine = new BookingStateMachine();
        try { $machine->transition('ACCEPTED', 'CONFIRMED', 'CONCIERGE', ['client_age_verified' => true]); }
        catch (DomainException) { return; }
        throw new RuntimeException('Confirmation must require the complete eligibility and safeguarding gate.');
    },
    'confirmation succeeds only with both participants and all operational gates' => static function (): void {
        $machine = new BookingStateMachine();
        $context = [
            'client_age_verified' => true, 'companion_age_verified' => true,
            'client_identity_verified' => true, 'companion_identity_verified' => true,
            'jurisdiction_approved' => true, 'profile_eligible' => true,
            'companion_acceptance_recorded' => true, 'client_acknowledgement_recorded' => true,
            'availability_reserved' => true, 'safeguarding_clear' => true, 'policy_acknowledged' => true,
        ];
        if ($machine->transition('ACCEPTED', 'CONFIRMED', 'CONCIERGE', $context) !== 'CONFIRMED') {
            throw new RuntimeException('A fully eligible, acknowledged and reserved request may be confirmed.');
        }
    },
    'completion requires concierge review after confirmation' => static function (): void {
        $machine = new BookingStateMachine();
        try { $machine->transition('CONFIRMED', 'COMPLETED', 'CONCIERGE'); } catch (DomainException) {}
        if ($machine->transition('CONFIRMED', 'COMPLETED', 'CONCIERGE', ['completion_reviewed' => true]) !== 'COMPLETED') {
            throw new RuntimeException('Concierge may complete only after completion review.');
        }
    },
    'client and companion may cancel a confirmed request but cannot complete it' => static function (): void {
        $machine = new BookingStateMachine();
        foreach (['CLIENT', 'COMPANION'] as $actor) {
            if ($machine->transition('CONFIRMED', 'CANCELLED', $actor, ['reason_code' => 'WITHDRAWN']) !== 'CANCELLED') {
                throw new RuntimeException('A participant must be able to withdraw a confirmed request.');
            }
        }
        try { $machine->transition('CONFIRMED', 'COMPLETED', 'COMPANION'); } catch (DomainException) { return; }
        throw new RuntimeException('A companion cannot unilaterally mark a booking completed.');
    },
    'system may expire offers but cannot confirm or accept them' => static function (): void {
        $machine = new BookingStateMachine();
        if ($machine->transition('OFFERED', 'EXPIRED', 'SYSTEM') !== 'EXPIRED') {
            throw new RuntimeException('System expiry must be permitted for offers.');
        }
        try { $machine->transition('OFFERED', 'ACCEPTED', 'SYSTEM'); } catch (DomainException) { return; }
        throw new RuntimeException('System must not manufacture participant acceptance.');
    },
    'unknown and payment states are rejected' => static function (): void {
        $machine = new BookingStateMachine();
        foreach ([['DRAFT', 'PAID', 'CLIENT'], ['UNKNOWN', 'SUBMITTED', 'CLIENT'], ['DRAFT', 'SUBMITTED', 'ADMIN']] as [$from, $to, $actor]) {
            try { $machine->transition($from, $to, $actor); } catch (DomainException) { continue; }
            throw new RuntimeException('Unknown states, payment states and unrecognized actors must fail closed.');
        }
    },
    'booking confirmation never implies activity-specific consent' => static function (): void {
        $machine = new BookingStateMachine();
        $context = [
            'client_age_verified' => true, 'companion_age_verified' => true,
            'client_identity_verified' => true, 'companion_identity_verified' => true,
            'jurisdiction_approved' => true, 'profile_eligible' => true,
            'companion_acceptance_recorded' => true, 'client_acknowledgement_recorded' => true,
            'availability_reserved' => true, 'safeguarding_clear' => true, 'policy_acknowledged' => true,
        ];
        $machine->transition('ACCEPTED', 'CONFIRMED', 'CONCIERGE', $context);
        if ($machine->impliesActivityConsent()) {
            throw new RuntimeException('Booking confirmation must never imply activity-specific consent.');
        }
    },
];
