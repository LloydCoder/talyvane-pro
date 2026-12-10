<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Session\SessionService;

final class BookingPolicyAcknowledgementService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly string $policyVersion,
    ) {
        if (preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $policyVersion) !== 1) {
            throw new DomainException('Booking policy version configuration is invalid.');
        }
    }

    public function acknowledge(string $sessionToken, string $bookingId, ?int $now = null): bool
    {
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || $bookingId === '') {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $bookingQuery = $this->pdo->prepare(
                'SELECT client_user_id, companion_profile_id, status
                 FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || $booking['status'] !== 'ACCEPTED') {
                $this->pdo->rollBack();
                return false;
            }

            $participant = hash_equals((string) $booking['client_user_id'], $actor->userId);
            if (!$participant && is_string($booking['companion_profile_id'])) {
                $owner = $this->pdo->prepare(
                    'SELECT owner_user_id FROM companion_profiles WHERE id = :id FOR UPDATE'
                );
                $owner->execute(['id' => $booking['companion_profile_id']]);
                $ownerId = $owner->fetchColumn();
                $participant = is_string($ownerId) && hash_equals($ownerId, $actor->userId);
            }
            if (!$participant) {
                $this->pdo->rollBack();
                return false;
            }

            $insert = $this->pdo->prepare(
                "INSERT INTO booking_policy_acknowledgements
                 (booking_id, user_id, policy_key, policy_version, acknowledged_at, revoked_at)
                 VALUES (:booking, :user, 'BOOKING_CONFIRMATION', :version, :acknowledged, NULL)
                 ON DUPLICATE KEY UPDATE acknowledged_at = acknowledged_at"
            );
            $insert->execute([
                'booking' => $bookingId,
                'user' => $actor->userId,
                'version' => $this->policyVersion,
                'acknowledged' => gmdate('Y-m-d H:i:s', $now ?? time()),
            ]);

            $current = $this->pdo->prepare(
                "SELECT revoked_at FROM booking_policy_acknowledgements
                 WHERE booking_id = :booking AND user_id = :user
                   AND policy_key = 'BOOKING_CONFIRMATION' AND policy_version = :version
                 LIMIT 1 FOR UPDATE"
            );
            $current->execute([
                'booking' => $bookingId,
                'user' => $actor->userId,
                'version' => $this->policyVersion,
            ]);
            $revokedAt = $current->fetchColumn();
            $this->pdo->commit();
            return $revokedAt === null;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
