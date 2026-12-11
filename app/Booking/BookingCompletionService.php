<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;

final class BookingCompletionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly BookingStateMachine $stateMachine = new BookingStateMachine(),
    ) {
    }

    public function complete(
        string $bookingId,
        string $conciergeUserId,
        int $authLevel,
        string $reasonCode,
    ): string {
        if ($bookingId === '' || $conciergeUserId === '' || $authLevel < 2
            || preg_match('/\\A[A-Z0-9_]{3,64}\\z/D', $reasonCode) !== 1) {
            throw new DomainException('An assigned MFA-authenticated concierge and valid completion reason are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT id, client_user_id, companion_profile_id, assigned_concierge_user_id, status
                 FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $query->execute(['id' => $bookingId]);
            $booking = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking)) {
                throw new DomainException('Booking request was not found.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant($bookingId, $conciergeUserId);
            if (!is_string($booking['assigned_concierge_user_id'])
                || !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])
                || !$this->authorization->allows(
                    $conciergeUserId,
                    'booking.manage',
                    ['owner_id' => (string) $booking['client_user_id']],
                    $authLevel
                )) {
                throw new DomainException('Only the assigned MFA-authenticated concierge may complete this booking.');
            }
            if ($booking['status'] === 'COMPLETED') {
                $existing = $this->pdo->prepare(
                    'SELECT id FROM booking_completion_reviews WHERE booking_id = :booking LIMIT 1'
                );
                $existing->execute(['booking' => $bookingId]);
                $existingId = $existing->fetchColumn();
                if (is_string($existingId)) {
                    $this->pdo->commit();
                    return $existingId;
                }
                throw new DomainException('Completed booking is missing its completion review.');
            }
            if (!in_array($booking['status'], ['CONFIRMED', 'DISPUTED'], true)) {
                throw new DomainException('Only a confirmed or independently cleared disputed booking can be completed.');
            }
            if ($booking['status'] === 'DISPUTED') {
                if ($reasonCode !== 'DISPUTE_RESOLVED') {
                    throw new DomainException('A disputed booking requires an explicit DISPUTE_RESOLVED concierge decision.');
                }
                $priorCompletion = $this->pdo->prepare(
                    'SELECT id FROM booking_completion_reviews WHERE booking_id = :booking LIMIT 1 FOR UPDATE'
                );
                $priorCompletion->execute(['booking' => $bookingId]);
                if ($priorCompletion->fetchColumn() !== false) {
                    throw new DomainException('A post-completion dispute cannot be completed a second time.');
                }
            }

            $review = $this->pdo->prepare(
                'SELECT reviewer_user_id, outcome FROM booking_safeguarding_reviews
                 WHERE booking_id = :booking AND superseded_at IS NULL
                 ORDER BY reviewed_at DESC, id DESC LIMIT 1 FOR UPDATE'
            );
            $review->execute(['booking' => $bookingId]);
            $reviewRow = $review->fetch(PDO::FETCH_ASSOC);
            $reviewer = is_array($reviewRow) && $reviewRow['outcome'] === 'CLEARED'
                ? $reviewRow['reviewer_user_id']
                : null;
            $companionOwner = null;
            if (is_string($booking['companion_profile_id'])) {
                $ownerQuery = $this->pdo->prepare(
                    'SELECT owner_user_id FROM companion_profiles WHERE id = :profile LIMIT 1 FOR UPDATE'
                );
                $ownerQuery->execute(['profile' => $booking['companion_profile_id']]);
                $companionOwner = $ownerQuery->fetchColumn();
            }
            if (!is_string($reviewer)
                || hash_equals($reviewer, $conciergeUserId)
                || hash_equals($reviewer, (string) $booking['client_user_id'])
                || (is_string($companionOwner) && hash_equals($reviewer, $companionOwner))
                || !$this->authorization->allows(
                    $reviewer,
                    'safety.case.manage',
                    ['booking_id' => $bookingId],
                    2
                )) {
                throw new DomainException('A current independent safeguarding clearance is required.');
            }

            $hold = $this->pdo->prepare(
                "SELECT id FROM booking_availability_holds
                 WHERE booking_id = :booking AND status = 'CONFIRMED'
                 ORDER BY created_at DESC LIMIT 1 FOR UPDATE"
            );
            $hold->execute(['booking' => $bookingId]);
            $holdId = $hold->fetchColumn();
            if (!is_string($holdId)) {
                throw new DomainException('A confirmed availability reservation is required for completion.');
            }

            $fromState = (string) $booking['status'];
            $this->stateMachine->transition($fromState, 'COMPLETED', 'CONCIERGE', ['completion_reviewed' => true]);
            $reviewId = self::uuidV4();
            $now = gmdate('Y-m-d H:i:s');
            $insertReview = $this->pdo->prepare(
                'INSERT INTO booking_completion_reviews
                 (id, booking_id, reviewer_user_id, outcome, reason_code, reviewed_at)
                 VALUES (:id, :booking, :reviewer, \'COMPLETED\', :reason, :reviewed)'
            );
            $insertReview->execute([
                'id' => $reviewId,
                'booking' => $bookingId,
                'reviewer' => $conciergeUserId,
                'reason' => $reasonCode,
                'reviewed' => $now,
            ]);

            $updateBooking = $this->pdo->prepare(
                "UPDATE booking_requests SET status = 'COMPLETED', updated_at = :updated
                 WHERE id = :id AND status = :from_state"
            );
            $updateBooking->execute(['updated' => $now, 'id' => $bookingId, 'from_state' => $fromState]);
            if ($updateBooking->rowCount() !== 1) {
                throw new DomainException('Booking state changed during completion review.');
            }
            $updateHold = $this->pdo->prepare(
                "UPDATE booking_availability_holds SET status = 'RELEASED'
                 WHERE booking_id = :booking AND status IN ('HELD', 'CONFIRMED')"
            );
            $updateHold->execute(['booking' => $bookingId]);
            if ($updateHold->rowCount() < 1) {
                throw new DomainException('Confirmed availability reservation could not be released.');
            }

            $sequence = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :booking'
            );
            $sequence->execute(['booking' => $bookingId]);
            $insertEvent = $this->pdo->prepare(
                'INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role,
                  reason_code, context_json, occurred_at)
                 VALUES (:booking, :sequence, :from_state, \'COMPLETED\', :actor, \'CONCIERGE\',
                         :reason, :context, :occurred)'
            );
            $sequenceNumber = (int) $sequence->fetchColumn();
            $insertEvent->execute([
                'booking' => $bookingId,
                'sequence' => $sequenceNumber,
                'from_state' => $fromState,
                'actor' => $conciergeUserId,
                'reason' => $reasonCode,
                'context' => json_encode(['completion_review_id' => $reviewId, 'availability_hold_id' => $holdId], JSON_THROW_ON_ERROR),
                'occurred' => $now,
            ]);

            $this->enqueue($bookingId, $sequenceNumber, (string) $booking['client_user_id'], $now);
            if (is_string($booking['companion_profile_id'])) {
                $owner = $this->pdo->prepare('SELECT owner_user_id FROM companion_profiles WHERE id = :id LIMIT 1');
                $owner->execute(['id' => $booking['companion_profile_id']]);
                $companionUserId = $owner->fetchColumn();
                if (is_string($companionUserId) && !hash_equals((string) $booking['client_user_id'], $companionUserId)) {
                    $this->enqueue($bookingId, $sequenceNumber, $companionUserId, $now);
                }
            }
            $this->pdo->commit();
            return $reviewId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function enqueue(string $bookingId, int $sequence, string $recipient, string $now): void
    {
        $insert = $this->pdo->prepare(
            "INSERT INTO booking_notification_outbox
             (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
              status, attempts, available_at, created_at)
             VALUES (:booking, :sequence, :recipient, 'EMAIL', 'booking.status_updated', JSON_OBJECT(),
                     'PENDING', 0, :available, :created)"
        );
        $insert->execute([
            'booking' => $bookingId, 'sequence' => $sequence, 'recipient' => $recipient,
            'available' => $now, 'created' => $now,
        ]);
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
