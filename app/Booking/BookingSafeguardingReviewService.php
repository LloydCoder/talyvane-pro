<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class BookingSafeguardingReviewService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly BookingStateMachine $stateMachine = new BookingStateMachine(),
    ) {
    }

    /** @return list<array{booking_id:string,status:string,service_code:string,jurisdiction_code:string,review_outcome:?string,created_at:string}> */
    public function queue(string $reviewerSessionToken, int $limit = 50, ?int $now = null): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('Safeguarding queue limit must be between 1 and 100.');
        }
        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null || $reviewer->authLevel < 2
            || !$this->authorization->allows($reviewer->userId, 'safety.case.read', [], $reviewer->authLevel)) {
            throw new DomainException('An MFA-authenticated safeguarding reviewer is required.');
        }
        $query = $this->pdo->prepare(
            "SELECT b.id, b.status, b.service_code, b.jurisdiction_code, b.created_at,
                    current_review.outcome AS review_outcome
             FROM booking_requests b
             LEFT JOIN booking_safeguarding_reviews current_review
               ON current_review.booking_id = b.id AND current_review.superseded_at IS NULL
             WHERE b.status IN ('ACCEPTED', 'CONFIRMED', 'DISPUTED')
               AND (current_review.id IS NULL OR current_review.outcome IN ('BLOCKED', 'ESCALATE'))
             ORDER BY b.created_at ASC, b.id ASC LIMIT {$limit}"
        );
        $query->execute();
        $items = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!$this->authorization->allows(
                $reviewer->userId,
                'safety.case.read',
                ['booking_id' => (string) $row['id']],
                $reviewer->authLevel
            )) {
                continue;
            }
            $items[] = [
                'booking_id' => (string) $row['id'],
                'status' => (string) $row['status'],
                'service_code' => (string) $row['service_code'],
                'jurisdiction_code' => (string) $row['jurisdiction_code'],
                'review_outcome' => $row['review_outcome'] === null ? null : (string) $row['review_outcome'],
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $items;
    }

    public function review(
        string $reviewerSessionToken,
        string $bookingId,
        string $outcome,
        string $reasonCode,
        ?int $now = null,
    ): string {
        $now ??= time();
        if (!in_array($outcome, ['CLEARED', 'BLOCKED', 'ESCALATE'], true)
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            throw new DomainException('Safeguarding review decision is invalid.');
        }

        $this->pdo->beginTransaction();
        try {
            // Keep the live session and MFA-gated permission check in the same
            // transaction as the safeguarding decision.
            $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
            if ($reviewer === null) {
                $this->pdo->commit();
                throw new DomainException('An authorized MFA-authenticated safeguarding reviewer is required.');
            }
            if ($reviewer->authLevel < 2
                || !$this->authorization->allows(
                    $reviewer->userId,
                    'safety.case.manage',
                    ['booking_id' => $bookingId],
                    $reviewer->authLevel
                )) {
                throw new DomainException('An authorized MFA-authenticated safeguarding reviewer is required.');
            }

            $bookingQuery = $this->pdo->prepare(
                'SELECT status, client_user_id, companion_profile_id, assigned_concierge_user_id FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || !in_array($booking['status'], ['ACCEPTED', 'CONFIRMED', 'DISPUTED'], true)) {
                throw new DomainException('Safeguarding review is unavailable for this booking state.');
            }
            $companionOwner = null;
            if (is_string($booking['companion_profile_id'])) {
                $ownerQuery = $this->pdo->prepare(
                    'SELECT owner_user_id FROM companion_profiles WHERE id = :profile LIMIT 1 FOR UPDATE'
                );
                $ownerQuery->execute(['profile' => $booking['companion_profile_id']]);
                $companionOwner = $ownerQuery->fetchColumn();
            }
            if (hash_equals((string) $booking['client_user_id'], $reviewer->userId)
                || (is_string($companionOwner) && hash_equals($companionOwner, $reviewer->userId))
                || (is_string($booking['assigned_concierge_user_id'])
                    && hash_equals($booking['assigned_concierge_user_id'], $reviewer->userId))) {
                throw new DomainException('Safeguarding review must be performed by an independent reviewer.');
            }

            $currentReviewQuery = $this->pdo->prepare(
                'SELECT reviewer_user_id, outcome FROM booking_safeguarding_reviews
                 WHERE booking_id = :booking AND superseded_at IS NULL
                 ORDER BY reviewed_at DESC, id DESC LIMIT 1 FOR UPDATE'
            );
            $currentReviewQuery->execute(['booking' => $bookingId]);
            $currentReview = $currentReviewQuery->fetch(PDO::FETCH_ASSOC);
            if (is_array($currentReview)
                && in_array($currentReview['outcome'], ['BLOCKED', 'ESCALATE'], true)
                && hash_equals((string) $currentReview['reviewer_user_id'], $reviewer->userId)) {
                throw new DomainException('A blocked or escalated safeguarding decision requires a different reviewer.');
            }

            $independentReviewers = [];
            if (in_array($outcome, ['BLOCKED', 'ESCALATE'], true)) {
                $reviewerQuery = $this->pdo->prepare(
                    "SELECT DISTINCT u.id
                     FROM users u
                     INNER JOIN user_roles ur ON ur.user_id = u.id
                     INNER JOIN roles r ON r.id = ur.role_id
                     WHERE u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                       AND r.role_slug = 'safety_reviewer' AND r.is_active = 1
                     ORDER BY u.id"
                );
                $reviewerQuery->execute();
                foreach ($reviewerQuery->fetchAll(PDO::FETCH_COLUMN) as $candidateId) {
                    if (!is_string($candidateId)
                        || hash_equals($candidateId, $reviewer->userId)
                        || hash_equals($candidateId, (string) $booking['client_user_id'])
                        || (is_string($companionOwner) && hash_equals($candidateId, $companionOwner))
                        || (is_string($booking['assigned_concierge_user_id'])
                            && hash_equals($candidateId, $booking['assigned_concierge_user_id']))) {
                        continue;
                    }
                    if ($this->authorization->allows(
                        $candidateId,
                        'safety.case.read',
                        ['booking_id' => $bookingId],
                        2
                    )) {
                        $independentReviewers[] = $candidateId;
                    }
                }
                if ($independentReviewers === []) {
                    throw new DomainException('An independent safeguarding reviewer is not available; the decision was not recorded.');
                }
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $supersede = $this->pdo->prepare(
                'UPDATE booking_safeguarding_reviews
                 SET superseded_at = :superseded
                 WHERE booking_id = :booking AND superseded_at IS NULL'
            );
            $supersede->execute(['superseded' => $timestamp, 'booking' => $bookingId]);

            $reviewId = self::uuidV4();
            $insert = $this->pdo->prepare(
                'INSERT INTO booking_safeguarding_reviews
                 (id, booking_id, reviewer_user_id, outcome, reason_code, reviewed_at, superseded_at)
                 VALUES (:id, :booking, :reviewer, :outcome, :reason, :reviewed, NULL)'
            );
            $insert->execute([
                'id' => $reviewId,
                'booking' => $bookingId,
                'reviewer' => $reviewer->userId,
                'outcome' => $outcome,
                'reason' => $reasonCode,
                'reviewed' => $timestamp,
            ]);
            $fromState = (string) $booking['status'];
            $toState = $fromState;
            if (in_array($outcome, ['BLOCKED', 'ESCALATE'], true) && $fromState === 'CONFIRMED') {
                $toState = $this->stateMachine->transition(
                    $fromState,
                    'DISPUTED',
                    'SAFETY',
                    ['reason_code' => $reasonCode]
                );
                $freeze = $this->pdo->prepare(
                    "UPDATE booking_requests SET status = 'DISPUTED', updated_at = :updated
                     WHERE id = :id AND status = 'CONFIRMED'"
                );
                $freeze->execute(['updated' => $timestamp, 'id' => $bookingId]);
                if ($freeze->rowCount() !== 1) {
                    throw new DomainException('Confirmed booking changed during safeguarding escalation.');
                }
            }

            $sequenceQuery = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1
                 FROM booking_events WHERE booking_id = :booking'
            );
            $sequenceQuery->execute(['booking' => $bookingId]);
            $event = $this->pdo->prepare(
                'INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role,
                  reason_code, context_json, occurred_at)
                 VALUES (:booking, :sequence, :from_state, :to_state, :actor, \'SAFETY\',
                         :reason, :context, :occurred)'
            );
            $sequenceNumber = (int) $sequenceQuery->fetchColumn();
            $event->execute([
                'booking' => $bookingId,
                'sequence' => $sequenceNumber,
                'from_state' => $fromState,
                'to_state' => $toState,
                'actor' => $reviewer->userId,
                'reason' => $reasonCode,
                'context' => json_encode(['review_id' => $reviewId, 'outcome' => $outcome], JSON_THROW_ON_ERROR),
                'occurred' => $timestamp,
            ]);

            if ($toState !== $fromState) {
                $participantRecipients = array_values(array_unique(array_filter([
                    (string) $booking['client_user_id'],
                    is_string($companionOwner) ? $companionOwner : null,
                ], static fn ($recipient): bool => is_string($recipient) && $recipient !== '')));
                $participantNotice = $this->pdo->prepare(
                    "INSERT INTO booking_notification_outbox
                     (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
                      status, attempts, available_at, created_at)
                     VALUES (:booking, :sequence, :recipient, 'EMAIL', 'booking.status_updated',
                             JSON_OBJECT(), 'PENDING', 0, :available, :created)"
                );
                foreach ($participantRecipients as $recipientId) {
                    $participantNotice->execute([
                        'booking' => $bookingId,
                        'sequence' => $sequenceNumber,
                        'recipient' => $recipientId,
                        'available' => $timestamp,
                        'created' => $timestamp,
                    ]);
                }
            }

            if ($independentReviewers !== []) {
                $notification = $this->pdo->prepare(
                    "INSERT INTO booking_notification_outbox
                     (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
                      status, attempts, available_at, created_at)
                     VALUES (:booking, :sequence, :recipient, 'EMAIL', 'booking.safeguarding_review_required',
                             JSON_OBJECT(), 'PENDING', 0, :available, :created)"
                );
                foreach ($independentReviewers as $recipientId) {
                    $notification->execute([
                        'booking' => $bookingId,
                        'sequence' => $sequenceNumber,
                        'recipient' => $recipientId,
                        'available' => $timestamp,
                        'created' => $timestamp,
                    ]);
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
