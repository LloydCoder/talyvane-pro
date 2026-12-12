<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class AvailabilityReservationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /**
     * Reserve a non-overlapping UTC interval for an accepted request.
     * The companion profile row is the serialization lock across all of that
     * profile's availability windows, including windows that overlap each other.
     */
    public function hold(
        string $bookingId,
        string $conciergeUserId,
        string $availabilityWindowId,
        string $startsAtUtc,
        string $endsAtUtc,
        string $expiresAtUtc,
        int $authLevel = 1,
    ): string {
        $start = self::utc($startsAtUtc);
        $end = self::utc($endsAtUtc);
        $expiry = self::utc($expiresAtUtc);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($start <= $now || $start >= $end || $expiry <= $now || $expiry >= $start) {
            throw new DomainException('Availability interval or hold expiry is invalid.');
        }

        $this->pdo->beginTransaction();
        try {
            $bookingQuery = $this->pdo->prepare(
                'SELECT id, client_user_id, companion_profile_id, assigned_concierge_user_id, status, jurisdiction_code
                 FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || $booking['status'] !== 'ACCEPTED'
                || !is_string($booking['companion_profile_id'])) {
                throw new DomainException('Only an accepted request with a selected companion can reserve availability.');
            }
            $jurisdictionDecision = (new JurisdictionPolicyService($this->pdo))->evaluate(
                (string) $booking['jurisdiction_code'],
                'BOOKING',
                $now
            );
            if ($jurisdictionDecision['allowed'] !== true) {
                throw new DomainException('Availability reservation is unavailable without a current exact-jurisdiction BOOKING approval.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant($bookingId, $conciergeUserId);
            if (!$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $booking['client_user_id']],
                $authLevel
            ) || !is_string($booking['assigned_concierge_user_id'])
                || !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])) {
                throw new DomainException('Only the assigned MFA-authenticated concierge may reserve this booking.');
            }

            $profileLock = $this->pdo->prepare('SELECT id FROM companion_profiles WHERE id = :id FOR UPDATE');
            $profileLock->execute(['id' => $booking['companion_profile_id']]);
            if ($profileLock->fetchColumn() === false) {
                throw new DomainException('Companion profile is unavailable.');
            }

            $windowQuery = $this->pdo->prepare(
                'SELECT id, companion_profile_id, starts_at_utc, ends_at_utc, status
                 FROM booking_availability_windows WHERE id = :id FOR UPDATE'
            );
            $windowQuery->execute(['id' => $availabilityWindowId]);
            $window = $windowQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($window) || $window['status'] !== 'OPEN'
                || !hash_equals((string) $booking['companion_profile_id'], (string) $window['companion_profile_id'])) {
                throw new DomainException('Availability window is not eligible for this request.');
            }
            if ($start < new DateTimeImmutable((string) $window['starts_at_utc'], new DateTimeZone('UTC'))
                || $end > new DateTimeImmutable((string) $window['ends_at_utc'], new DateTimeZone('UTC'))) {
                throw new DomainException('Requested interval falls outside the availability window.');
            }



            $existingHold = $this->pdo->prepare(
                "SELECT id FROM booking_availability_holds
                 WHERE booking_id = :booking AND status = 'HELD' AND expires_at > UTC_TIMESTAMP()
                 LIMIT 1 FOR UPDATE"
            );
            $existingHold->execute(['booking' => $bookingId]);
            if ($existingHold->fetchColumn() !== false) {
                throw new DomainException('A booking may have only one active availability hold.');
            }

            $overlap = $this->pdo->prepare(
                "SELECT h.id
                 FROM booking_availability_holds h
                 INNER JOIN booking_availability_windows w ON w.id = h.availability_window_id
                 WHERE w.companion_profile_id = :profile
                   AND (h.status = 'CONFIRMED' OR (h.status = 'HELD' AND h.expires_at > :now))
                   AND h.starts_at_utc < :requested_end
                   AND h.ends_at_utc > :requested_start
                 LIMIT 1 FOR UPDATE"
            );
            $nowSql = $now->format('Y-m-d H:i:s');
            $overlap->execute([
                'profile' => $booking['companion_profile_id'],
                'now' => $nowSql,
                'requested_end' => $end->format('Y-m-d H:i:s'),
                'requested_start' => $start->format('Y-m-d H:i:s'),
            ]);
            if ($overlap->fetchColumn() !== false) {
                throw new DomainException('The requested availability interval is no longer available.');
            }

            $holdId = self::uuidV4();
            $insert = $this->pdo->prepare(
                "INSERT INTO booking_availability_holds
                 (id, booking_id, availability_window_id, starts_at_utc, ends_at_utc, status, expires_at, created_at)
                 VALUES (:id, :booking, :window, :start, :end, 'HELD', :expires, :created)"
            );
            $insert->execute([
                'id' => $holdId, 'booking' => $bookingId, 'window' => $availabilityWindowId,
                'start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s'),
                'expires' => $expiry->format('Y-m-d H:i:s'), 'created' => $nowSql,
            ]);
            $sequence = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :booking'
            );
            $sequence->execute(['booking' => $bookingId]);
            $event = $this->pdo->prepare(
                'INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role,
                  reason_code, context_json, occurred_at)
                 VALUES (:booking, :sequence, \'ACCEPTED\', \'ACCEPTED\', :actor, \'CONCIERGE\',
                         \'AVAILABILITY_HELD\', :context, :occurred)'
            );
            $event->execute([
                'booking' => $bookingId,
                'sequence' => (int) $sequence->fetchColumn(),
                'actor' => $conciergeUserId,
                'context' => json_encode(['availability_hold_id' => $holdId], JSON_THROW_ON_ERROR),
                'occurred' => $nowSql,
            ]);
            $this->pdo->commit();
            return $holdId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function release(string $holdId, string $conciergeUserId, int $authLevel = 1): void
    {
        $this->setStatus($holdId, $conciergeUserId, 'RELEASED', $authLevel);
    }

    private function setStatus(string $holdId, string $conciergeUserId, string $status, int $authLevel): void
    {
        $this->pdo->beginTransaction();
        try {
            $reference = $this->pdo->prepare(
                'SELECT booking_id FROM booking_availability_holds WHERE id = :id LIMIT 1'
            );
            $reference->execute(['id' => $holdId]);
            $bookingId = $reference->fetchColumn();
            if (!is_string($bookingId)) {
                throw new DomainException('Availability hold is not active.');
            }
            $bookingQuery = $this->pdo->prepare(
                'SELECT client_user_id, assigned_concierge_user_id FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            $holdQuery = $this->pdo->prepare(
                'SELECT id, status, expires_at FROM booking_availability_holds
                 WHERE id = :id AND booking_id = :booking FOR UPDATE'
            );
            $holdQuery->execute(['id' => $holdId, 'booking' => $bookingId]);
            $hold = $holdQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || !is_array($hold) || $hold['status'] !== 'HELD') {
                throw new DomainException('Availability hold is not active.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant($bookingId, $conciergeUserId);
            if (!$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $booking['client_user_id']],
                $authLevel
            ) || !is_string($booking['assigned_concierge_user_id'])
                || !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])) {
                throw new DomainException('Only the assigned MFA-authenticated concierge may change this hold.');
            }
            if ($status === 'CONFIRMED'
                && new DateTimeImmutable((string) $hold['expires_at'], new DateTimeZone('UTC'))
                    <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
                throw new DomainException('Availability hold has expired.');
            }
            $update = $this->pdo->prepare('UPDATE booking_availability_holds SET status = :status WHERE id = :id');
            $update->execute(['status' => $status, 'id' => $holdId]);
            $sequence = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :booking'
            );
            $sequence->execute(['booking' => $bookingId]);
            $currentState = $this->pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
            $currentState->execute(['id' => $bookingId]);
            $state = (string) $currentState->fetchColumn();
            $event = $this->pdo->prepare(
                'INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role,
                  reason_code, context_json, occurred_at)
                 VALUES (:booking, :sequence, :from_state, :to_state, :actor, \'CONCIERGE\',
                         \'AVAILABILITY_HOLD_RELEASED\', :context, UTC_TIMESTAMP())'
            );
            $event->execute([
                'booking' => $bookingId,
                'sequence' => (int) $sequence->fetchColumn(),
                'from_state' => $state,
                'to_state' => $state,
                'actor' => $conciergeUserId,
                'context' => json_encode(['availability_hold_id' => $holdId], JSON_THROW_ON_ERROR),
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function expireDue(int $limit = 50): int
    {
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('Availability expiry batch must be between 1 and 100.');
        }
        $this->pdo->beginTransaction();
        try {
            // Discover candidates without locking holds. Then lock booking -> hold,
            // matching cancellation and manual release to avoid lock-order deadlocks.
            $query = $this->pdo->query(
                "SELECT id, booking_id FROM booking_availability_holds
                 WHERE status = 'HELD'
                   AND (expires_at <= UTC_TIMESTAMP() OR ends_at_utc <= UTC_TIMESTAMP())
                 ORDER BY expires_at, id LIMIT " . $limit
            );
            $candidates = $query->fetchAll(PDO::FETCH_ASSOC);
            $count = 0;
            foreach ($candidates as $candidate) {
                $bookingQuery = $this->pdo->prepare(
                    'SELECT status FROM booking_requests WHERE id = :id FOR UPDATE'
                );
                $bookingQuery->execute(['id' => $candidate['booking_id']]);
                $bookingState = $bookingQuery->fetchColumn();
                if (!is_string($bookingState)) {
                    continue;
                }
                $holdQuery = $this->pdo->prepare(
                    'SELECT id, status, expires_at, ends_at_utc
                     FROM booking_availability_holds
                     WHERE id = :id AND booking_id = :booking FOR UPDATE'
                );
                $holdQuery->execute(['id' => $candidate['id'], 'booking' => $candidate['booking_id']]);
                $hold = $holdQuery->fetch(PDO::FETCH_ASSOC);
                if (!is_array($hold) || $hold['status'] !== 'HELD'
                    || (strtotime((string) $hold['expires_at'] . ' UTC') > time()
                        && strtotime((string) $hold['ends_at_utc'] . ' UTC') > time())) {
                    continue;
                }
                $update = $this->pdo->prepare(
                    "UPDATE booking_availability_holds SET status = 'EXPIRED'
                     WHERE id = :id AND status = 'HELD'"
                );
                $update->execute(['id' => $hold['id']]);
                if ($update->rowCount() !== 1) {
                    continue;
                }
                $sequence = $this->pdo->prepare(
                    'SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :booking'
                );
                $sequence->execute(['booking' => $candidate['booking_id']]);
                $event = $this->pdo->prepare(
                    'INSERT INTO booking_events
                     (booking_id, sequence_number, from_state, to_state, actor_role, reason_code, context_json, occurred_at)
                     VALUES (:booking, :sequence, :from_state, :to_state, \'SYSTEM\', \'AVAILABILITY_HOLD_EXPIRED\',
                             :context, UTC_TIMESTAMP())'
                );
                $event->execute([
                    'booking' => $candidate['booking_id'],
                    'sequence' => (int) $sequence->fetchColumn(),
                    'from_state' => $bookingState,
                    'to_state' => $bookingState,
                    'context' => json_encode(['availability_hold_id' => $hold['id']], JSON_THROW_ON_ERROR),
                ]);
                ++$count;
            }
            $this->pdo->commit();
            return $count;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function utc(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date instanceof DateTimeImmutable || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new DomainException('UTC datetime must use YYYY-MM-DD HH:MM:SS.');
        }
        return $date;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
