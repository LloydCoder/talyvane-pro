<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;

final class BookingConciergeOperationsService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly BookingStateMachine $stateMachine = new BookingStateMachine(),
        private readonly array $approvedJurisdictions = [],
    ) {
    }

    /**
     * Returns only operational metadata; encrypted contact and itinerary fields are never selected.
     *
     * @return list<array{booking_id:string,status:string,service_code:string,jurisdiction_code:string,assigned:bool,created_at:string,updated_at:string}>
     */
    public function queue(string $conciergeUserId, int $authLevel, int $limit = 50): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('Concierge queue limit must be between 1 and 100.');
        }
        $query = $this->pdo->prepare(
            "SELECT b.id, b.client_user_id, b.status, b.service_code, b.jurisdiction_code,
                    b.assigned_concierge_user_id, b.created_at, b.updated_at
             FROM booking_requests b
             WHERE b.status IN ('SUBMITTED', 'TRIAGED', 'NEEDS_INFORMATION', 'OFFERED', 'ACCEPTED', 'CONFIRMED', 'DISPUTED')
               AND (b.assigned_concierge_user_id IS NULL OR b.assigned_concierge_user_id = :assignee)
               AND b.client_user_id <> :client_actor
               AND NOT EXISTS (
                   SELECT 1 FROM companion_profiles cp
                   WHERE cp.id = b.companion_profile_id AND cp.owner_user_id = :companion_actor
               )
             ORDER BY b.created_at ASC, b.id ASC LIMIT {$limit}"
        );
        $query->execute([
            'assignee' => $conciergeUserId,
            'client_actor' => $conciergeUserId,
            'companion_actor' => $conciergeUserId,
        ]);
        $items = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $row['client_user_id']],
                $authLevel
            )) {
                continue;
            }
            $items[] = [
                'booking_id' => (string) $row['id'],
                'status' => (string) $row['status'],
                'service_code' => (string) $row['service_code'],
                'jurisdiction_code' => (string) $row['jurisdiction_code'],
                'assigned' => is_string($row['assigned_concierge_user_id'])
                    && hash_equals($conciergeUserId, $row['assigned_concierge_user_id']),
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }
        return $items;
    }

    public function triage(string $bookingId, string $conciergeUserId, int $authLevel): void
    {
        $this->pdo->beginTransaction();
        try {
            $booking = $this->lockBooking($bookingId);
            $this->assertManageAccess($booking, $conciergeUserId, $authLevel);
            if ($booking['status'] !== 'SUBMITTED'
                || (is_string($booking['assigned_concierge_user_id'])
                    && !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id']))) {
                throw new DomainException('Booking is not available for this concierge to triage.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertJurisdiction((string) $booking['jurisdiction_code'], $this->approvedJurisdictions);
            (new BookingParticipantEligibility($this->pdo))->assertVerifiedAdult((string) $booking['client_user_id'], (string) $booking['jurisdiction_code']);
            $this->stateMachine->transition('SUBMITTED', 'TRIAGED', 'CONCIERGE');
            $now = gmdate('Y-m-d H:i:s');
            $update = $this->pdo->prepare(
                "UPDATE booking_requests SET status = 'TRIAGED', assigned_concierge_user_id = :assignee,
                 updated_at = :updated WHERE id = :id AND status = 'SUBMITTED'"
            );
            $update->execute(['assignee' => $conciergeUserId, 'updated' => $now, 'id' => $bookingId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Booking state changed during triage.');
            }
            $this->event($bookingId, 'SUBMITTED', 'TRIAGED', $conciergeUserId, 'CONCIERGE', null, [
                'assigned_concierge_user_id' => $conciergeUserId,
            ], $now);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function assign(
        string $bookingId,
        string $conciergeUserId,
        int $authLevel,
        string $targetConciergeUserId,
    ): void {
        $this->pdo->beginTransaction();
        try {
            $booking = $this->lockBooking($bookingId);
            $this->assertManageAccess($booking, $conciergeUserId, $authLevel);
            if (!in_array($booking['status'], ['SUBMITTED', 'TRIAGED', 'NEEDS_INFORMATION'], true)) {
                throw new DomainException('Only open concierge requests can be assigned.');
            }
            if (is_string($booking['assigned_concierge_user_id'])
                && !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])) {
                throw new DomainException('Only the currently assigned concierge may reassign this request.');
            }
            $target = $this->pdo->prepare(
                "SELECT 1 FROM users u
                 INNER JOIN user_roles ur ON ur.user_id = u.id
                 INNER JOIN roles r ON r.id = ur.role_id
                 WHERE u.id = :user AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                   AND r.role_slug = 'concierge_operator' AND r.is_active = 1 LIMIT 1 FOR UPDATE"
            );
            $target->execute(['user' => $targetConciergeUserId]);
            if ($target->fetchColumn() === false) {
                throw new DomainException('Target concierge is not eligible for assignment.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant($bookingId, $targetConciergeUserId);
            $now = gmdate('Y-m-d H:i:s');
            $update = $this->pdo->prepare(
                'UPDATE booking_requests SET assigned_concierge_user_id = :assignee, updated_at = :updated
                 WHERE id = :id'
            );
            $update->execute(['assignee' => $targetConciergeUserId, 'updated' => $now, 'id' => $bookingId]);
            $this->event(
                $bookingId, (string) $booking['status'], (string) $booking['status'],
                $conciergeUserId, 'CONCIERGE', 'ASSIGNED', ['assigned_concierge_user_id' => $targetConciergeUserId], $now
            );
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function requestInformation(
        string $bookingId,
        string $conciergeUserId,
        int $authLevel,
        string $reasonCode,
    ): void {
        if (preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            throw new DomainException('A valid clarification reason code is required.');
        }
        $this->pdo->beginTransaction();
        try {
            $booking = $this->lockBooking($bookingId);
            $this->assertManageAccess($booking, $conciergeUserId, $authLevel);
            if ($booking['status'] !== 'TRIAGED'
                || !is_string($booking['assigned_concierge_user_id'])
                || !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])) {
                throw new DomainException('Only the assigned concierge may request clarification.');
            }
            $this->stateMachine->transition('TRIAGED', 'NEEDS_INFORMATION', 'CONCIERGE', ['reason_code' => $reasonCode]);
            $now = gmdate('Y-m-d H:i:s');
            $update = $this->pdo->prepare(
                "UPDATE booking_requests SET status = 'NEEDS_INFORMATION', updated_at = :updated
                 WHERE id = :id AND status = 'TRIAGED'"
            );
            $update->execute(['updated' => $now, 'id' => $bookingId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Booking state changed while requesting clarification.');
            }
            $this->event($bookingId, 'TRIAGED', 'NEEDS_INFORMATION', $conciergeUserId, 'CONCIERGE', $reasonCode, [], $now);
            $this->notifyClient($bookingId, (string) $booking['client_user_id'], $now);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function lockBooking(string $bookingId): array
    {
        $query = $this->pdo->prepare('SELECT * FROM booking_requests WHERE id = :id FOR UPDATE');
        $query->execute(['id' => $bookingId]);
        $booking = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)) {
            throw new DomainException('Booking request is unavailable.');
        }
        return $booking;
    }

    /** @param array<string, mixed> $booking */
    private function assertManageAccess(array $booking, string $userId, int $authLevel): void
    {
        if (!$this->authorization->allows(
            $userId,
            'booking.manage',
            ['owner_id' => (string) $booking['client_user_id']],
            $authLevel
        )) {
            throw new DomainException('Concierge is not authorized for this booking.');
        }
        (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant(
            (string) $booking['id'],
            $userId
        );
    }

    /** @param array<string, string> $context */
    private function event(
        string $bookingId,
        string $from,
        string $to,
        ?string $actor,
        string $role,
        ?string $reason,
        array $context,
        string $now,
    ): void {
        $sequence = $this->pdo->prepare(
            'SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :booking'
        );
        $sequence->execute(['booking' => $bookingId]);
        $insert = $this->pdo->prepare(
            'INSERT INTO booking_events
             (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role, reason_code, context_json, occurred_at)
             VALUES (:booking, :sequence, :from_state, :to_state, :actor, :role, :reason, :context, :occurred)'
        );
        $insert->execute([
            'booking' => $bookingId, 'sequence' => (int) $sequence->fetchColumn(),
            'from_state' => $from, 'to_state' => $to, 'actor' => $actor, 'role' => $role,
            'reason' => $reason, 'context' => json_encode($context, JSON_THROW_ON_ERROR), 'occurred' => $now,
        ]);
    }

    private function notifyClient(string $bookingId, string $clientUserId, string $now): void
    {
        $sequence = $this->pdo->prepare(
            'SELECT MAX(sequence_number) FROM booking_events WHERE booking_id = :booking'
        );
        $sequence->execute(['booking' => $bookingId]);
        $insert = $this->pdo->prepare(
            "INSERT INTO booking_notification_outbox
             (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
              status, attempts, available_at, created_at)
             VALUES (:booking, :sequence, :recipient, 'EMAIL', 'booking.status_updated', JSON_OBJECT(),
                     'PENDING', 0, :available, :created)"
        );
        $insert->execute([
            'booking' => $bookingId, 'sequence' => (int) $sequence->fetchColumn(),
            'recipient' => $clientUserId, 'available' => $now, 'created' => $now,
        ]);
    }
}
