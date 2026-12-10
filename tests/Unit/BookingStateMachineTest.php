<?php

declare(strict_types=1);

use Talyvane\Booking\BookingStateMachine;

return [
    'booking state machine exposes only non-payment workflow states' => static function (): void {
        $states = (new BookingStateMachine())->states();
        foreach (['DRAFT', 'SUBMITTED', 'TRIAGED', 'NEEDS_INFORMATION', 'OFFERED', 'ACCEPTED', 'CONFIRMED', 'DECLINED', 'CANCELLED', 'EXPIRED', 'COMPLETED', 'DISPUTED'] as $state) {
            if (!in_array($state, $states, true)) {
                throw new RuntimeException('Missing supported state: ' . $state);
            }
        }
        foreach (['PAID', 'PAYMENT_PENDING', 'CHECKOUT'] as $forbidden) {
            if (in_array($forbidden, $states, true)) {
                throw new RuntimeException('Payment state must not exist: ' . $forbidden);
            }
        }
    },
    'client can submit own draft and cannot triage or offer a request' => static function (): void {
        $machine = new BookingStateMachine();
        if ($machine->transition('DRAFT', 'SUBMITTED', 'CLIENT') !== 'SUBMITTED') {
            throw new RuntimeException('Client draft submission failed.');
        }
        if ($machine->canTransition('SUBMITTED', 'TRIAGED', 'CLIENT')
            || $machine->canTransition('TRIAGED', 'OFFERED', 'CLIENT')) {
            throw new RuntimeException('Client must not perform concierge transitions.');
        }
    },
    'only companion can accept or decline an offer' => static function (): void {
        $machine = new BookingStateMachine();
        if (!$machine->canTransition('OFFERED', 'ACCEPTED', 'COMPANION')
            || !$machine->canTransition('OFFERED', 'DECLINED', 'COMPANION', ['reason_code' => 'COMPANION_DECLINED'])) {
            throw new RuntimeException('Companion response transitions should be available with required decline reason.');
        }
        foreach (['CLIENT', 'CONCIERGE', 'SYSTEM'] as $role) {
            if ($machine->canTransition('OFFERED', 'ACCEPTED', $role)) {
                throw new RuntimeException('Only the companion may accept an offer.');
            }
        }
    },
    'confirmation requires every identity eligibility jurisdiction availability and safeguarding gate' => static function (): void {
        $machine = new BookingStateMachine();
        $gates = [
            'client_age_verified', 'companion_age_verified',
            'client_identity_verified', 'companion_identity_verified',
            'jurisdiction_approved', 'profile_eligible',
            'companion_acceptance_recorded', 'client_acknowledgement_recorded',
            'availability_reserved', 'safeguarding_clear', 'policy_acknowledged',
        ];
        $complete = array_fill_keys($gates, true);
        if (!$machine->canTransition('ACCEPTED', 'CONFIRMED', 'CONCIERGE', $complete)) {
            throw new RuntimeException('All confirmation gates should permit confirmation.');
        }
        foreach ($gates as $missing) {
            $context = $complete;
            unset($context[$missing]);
            if ($machine->canTransition('ACCEPTED', 'CONFIRMED', 'CONCIERGE', $context)) {
                throw new RuntimeException('Confirmation must fail when gate is absent: ' . $missing);
            }
        }
    },
    'completion requires concierge review' => static function (): void {
        $machine = new BookingStateMachine();
        if ($machine->canTransition('CONFIRMED', 'COMPLETED', 'CONCIERGE')) {
            throw new RuntimeException('Completion without review must be rejected.');
        }
        if (!$machine->canTransition('CONFIRMED', 'COMPLETED', 'CONCIERGE', ['completion_reviewed' => true])) {
            throw new RuntimeException('Reviewed completion should be permitted.');
        }
    },
    'decline cancellation and dispute require reason codes' => static function (): void {
        $machine = new BookingStateMachine();
        $cases = [
            ['SUBMITTED', 'DECLINED', 'CONCIERGE'],
            ['CONFIRMED', 'CANCELLED', 'CLIENT'],
            ['CONFIRMED', 'DISPUTED', 'COMPANION'],
        ];
        foreach ($cases as [$from, $to, $role]) {
            if ($machine->canTransition($from, $to, $role)) {
                throw new RuntimeException('Missing reason code must reject ' . $to . '.');
            }
            if (!$machine->canTransition($from, $to, $role, ['reason_code' => 'POLICY_REVIEW'])) {
                throw new RuntimeException('Valid reason code should permit ' . $to . '.');
            }
        }
    },
    'safeguarding can freeze a confirmed booking and only concierge can resolve it' => static function (): void {
        $machine = new BookingStateMachine();
        if (!$machine->canTransition('CONFIRMED', 'DISPUTED', 'SAFETY', ['reason_code' => 'SAFEGUARDING_ESCALATION'])
            || $machine->canTransition('ACCEPTED', 'DISPUTED', 'SAFETY', ['reason_code' => 'SAFEGUARDING_ESCALATION'])
            || !$machine->canTransition('DISPUTED', 'COMPLETED', 'CONCIERGE', ['completion_reviewed' => true])
            || $machine->canTransition('DISPUTED', 'COMPLETED', 'SAFETY', ['completion_reviewed' => true])) {
            throw new RuntimeException('Safeguarding freeze and concierge resolution transitions must remain narrowly scoped.');
        }
    },
    'system expiry is restricted to offers and accepted offers' => static function (): void {
        $machine = new BookingStateMachine();
        if (!$machine->canTransition('OFFERED', 'EXPIRED', 'SYSTEM')
            || !$machine->canTransition('ACCEPTED', 'EXPIRED', 'SYSTEM')
            || $machine->canTransition('CONFIRMED', 'EXPIRED', 'SYSTEM')) {
            throw new RuntimeException('System expiry scope is incorrect.');
        }
    },
    'unknown states and unauthorized transitions fail closed' => static function (): void {
        $machine = new BookingStateMachine();
        if ($machine->canTransition('UNKNOWN', 'CONFIRMED', 'CONCIERGE')
            || $machine->canTransition('DRAFT', 'CONFIRMED', 'CONCIERGE')
            || $machine->canTransition('CONFIRMED', 'DRAFT', 'SYSTEM')) {
            throw new RuntimeException('Unknown or unauthorized transitions must be denied.');
        }
    },
    'booking confirmation never implies activity-specific consent' => static function (): void {
        if ((new BookingStateMachine())->impliesActivityConsent()) {
            throw new RuntimeException('Booking confirmation must never imply activity consent.');
        }
    },
    'booking lifecycle never introduces a payment state' => static function (): void {
        if (in_array('PAID', (new BookingStateMachine())->states(), true)) {
            throw new RuntimeException('Phase 6 must not introduce payment states.');
        }
    },
];
