<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;

final class BookingStateMachine
{
    private const STATES = [
        'DRAFT',
        'SUBMITTED',
        'TRIAGED',
        'NEEDS_INFORMATION',
        'OFFERED',
        'ACCEPTED',
        'CONFIRMED',
        'DECLINED',
        'CANCELLED',
        'EXPIRED',
        'COMPLETED',
        'DISPUTED',
    ];

    private const TRANSITIONS = [
        'CLIENT' => [
            'DRAFT' => ['SUBMITTED', 'CANCELLED'],
            'SUBMITTED' => ['CANCELLED'],
            'TRIAGED' => ['CANCELLED'],
            'NEEDS_INFORMATION' => ['TRIAGED', 'CANCELLED'],
            'OFFERED' => ['CANCELLED'],
            'ACCEPTED' => ['CANCELLED'],
            'CONFIRMED' => ['CANCELLED', 'DISPUTED'],
            'COMPLETED' => ['DISPUTED'],
        ],
        'COMPANION' => [
            'OFFERED' => ['ACCEPTED', 'DECLINED'],
            'ACCEPTED' => ['CANCELLED'],
            'CONFIRMED' => ['CANCELLED', 'DISPUTED'],
            'COMPLETED' => ['DISPUTED'],
        ],
        'CONCIERGE' => [
            'SUBMITTED' => ['TRIAGED', 'DECLINED', 'CANCELLED'],
            'TRIAGED' => ['NEEDS_INFORMATION', 'OFFERED', 'DECLINED', 'CANCELLED'],
            'NEEDS_INFORMATION' => ['TRIAGED', 'DECLINED', 'CANCELLED'],
            'OFFERED' => ['EXPIRED', 'DECLINED', 'CANCELLED'],
            'ACCEPTED' => ['CONFIRMED', 'DECLINED', 'EXPIRED', 'CANCELLED'],
            'CONFIRMED' => ['COMPLETED', 'CANCELLED', 'DISPUTED'],
            'DISPUTED' => ['CANCELLED', 'COMPLETED'],
        ],
        'SAFETY' => [
            'CONFIRMED' => ['DISPUTED'],
        ],
        'SYSTEM' => [
            'OFFERED' => ['EXPIRED'],
            'ACCEPTED' => ['EXPIRED'],
        ],
    ];

    private const CONFIRMATION_GATES = [
        'client_age_verified',
        'companion_age_verified',
        'client_identity_verified',
        'companion_identity_verified',
        'jurisdiction_approved',
        'profile_eligible',
        'companion_acceptance_recorded',
        'client_acknowledgement_recorded',
        'availability_reserved',
        'safeguarding_clear',
        'policy_acknowledged',
    ];

    /**
     * Apply a role-authorized transition. This pure policy object does not persist state;
     * callers must perform the transition and event insert in one database transaction.
     *
     * @param array<string, mixed> $context
     */
    public function transition(string $from, string $to, string $actorRole, array $context = []): string
    {
        if (!in_array($from, self::STATES, true) || !in_array($to, self::STATES, true)) {
            throw new DomainException('Unknown booking state.');
        }

        $allowed = self::TRANSITIONS[$actorRole][$from] ?? [];
        if (!in_array($to, $allowed, true)) {
            throw new DomainException('Booking transition is not authorized for this actor.');
        }

        if ($to === 'CONFIRMED') {
            foreach (self::CONFIRMATION_GATES as $gate) {
                if (($context[$gate] ?? false) !== true) {
                    throw new DomainException('Booking confirmation requirements are not satisfied.');
                }
            }
        }

        if ($to === 'COMPLETED' && ($context['completion_reviewed'] ?? false) !== true) {
            throw new DomainException('Booking completion requires concierge review.');
        }

        if (in_array($to, ['DECLINED', 'CANCELLED', 'DISPUTED'], true)
            && (!is_string($context['reason_code'] ?? null) || trim($context['reason_code']) === '')) {
            throw new DomainException('A reason code is required for this booking transition.');
        }

        return $to;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function canTransition(string $from, string $to, string $actorRole, array $context = []): bool
    {
        try {
            $this->transition($from, $to, $actorRole, $context);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /** Booking confirmation is never activity-specific consent. */
    public function impliesActivityConsent(): bool
    {
        return false;
    }

    /** @return list<string> */
    public function states(): array
    {
        return self::STATES;
    }
}
