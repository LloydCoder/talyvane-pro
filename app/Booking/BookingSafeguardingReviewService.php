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
    ) {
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

        $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
        if ($reviewer === null || $reviewer->authLevel < 2
            || !$this->authorization->allows(
                $reviewer->userId,
                'safety.case.manage',
                ['booking_id' => $bookingId],
                $reviewer->authLevel
            )) {
            throw new DomainException('An authorized MFA-authenticated safeguarding reviewer is required.');
        }

        $this->pdo->beginTransaction();
        try {
            $bookingQuery = $this->pdo->prepare(
                'SELECT status FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            if ($bookingQuery->fetchColumn() !== 'ACCEPTED') {
                throw new DomainException('Safeguarding review is only available for an accepted booking request.');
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
