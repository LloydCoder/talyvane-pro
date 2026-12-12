<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class BookingAvailabilityWindowService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly array $approvedJurisdictions,
    ) {
    }

    public function create(
        string $sessionToken,
        string $profileId,
        string $startsAtUtc,
        string $endsAtUtc,
        ?int $now = null,
    ): string {
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null || $profileId === '') {
            throw new DomainException('An authenticated companion and profile are required.');
        }
        $start = self::utc($startsAtUtc);
        $end = self::utc($endsAtUtc);
        $current = new DateTimeImmutable('@' . ($now ?? time()));
        if ($start <= $current || $end <= $start
            || $end->getTimestamp() - $start->getTimestamp() > 86400) {
            throw new DomainException('Availability window must be a future interval no longer than 24 hours.');
        }

        $this->pdo->beginTransaction();
        try {
            $profileQuery = $this->pdo->prepare(
                'SELECT id, owner_user_id, country_code, lifecycle_state, publication_consent_at,
                        publication_consent_revoked_at, jurisdiction_status
                 FROM companion_profiles WHERE id = :profile FOR UPDATE'
            );
            $profileQuery->execute(['profile' => $profileId]);
            $profile = $profileQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($profile)
                || !is_string($profile['owner_user_id'])
                || !hash_equals($identity->userId, $profile['owner_user_id'])
                || $profile['lifecycle_state'] !== 'PUBLISHED'
                || $profile['publication_consent_at'] === null
                || $profile['publication_consent_revoked_at'] !== null
                || $profile['jurisdiction_status'] !== 'APPROVED') {
                throw new DomainException('Only the eligible owner of a published profile may manage availability.');
            }
            $eligibility = new BookingParticipantEligibility($this->pdo);
            $eligibility->assertVerifiedAdult($identity->userId, (string) $profile['country_code'], $current->getTimestamp());
            $eligibility->assertJurisdiction((string) $profile['country_code'], $this->approvedJurisdictions);
            $bookingDecision = (new JurisdictionPolicyService($this->pdo))->evaluate(
                (string) $profile['country_code'],
                'BOOKING',
                $current
            );
            if ($bookingDecision['allowed'] !== true) {
                throw new DomainException('Availability cannot be published without a current exact-jurisdiction BOOKING approval.');
            }

            $overlap = $this->pdo->prepare(
                "SELECT id FROM booking_availability_windows
                 WHERE companion_profile_id = :profile AND status = 'OPEN'
                   AND starts_at_utc < :end AND ends_at_utc > :start
                 LIMIT 1 FOR UPDATE"
            );
            $overlap->execute([
                'profile' => $profileId,
                'end' => $end->format('Y-m-d H:i:s'),
                'start' => $start->format('Y-m-d H:i:s'),
            ]);
            if ($overlap->fetchColumn() !== false) {
                throw new DomainException('Availability windows for this profile must not overlap.');
            }

            $windowId = self::uuidV4();
            $insert = $this->pdo->prepare(
                "INSERT INTO booking_availability_windows
                 (id, companion_profile_id, starts_at_utc, ends_at_utc, status, created_at, updated_at)
                 VALUES (:id, :profile, :start, :end, 'OPEN', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $insert->execute([
                'id' => $windowId,
                'profile' => $profileId,
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $end->format('Y-m-d H:i:s'),
            ]);
            $audit = $this->pdo->prepare(
                "INSERT INTO security_events (user_id, event_code, context_json, created_at)
                 VALUES (:user, 'BOOKING_AVAILABILITY_WINDOW_CREATED', :context, UTC_TIMESTAMP())"
            );
            $audit->execute([
                'user' => $identity->userId,
                'context' => json_encode(['window_id' => $windowId, 'profile_id' => $profileId], JSON_THROW_ON_ERROR),
            ]);
            $this->pdo->commit();
            return $windowId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array{id:string,starts_at_utc:string,ends_at_utc:string,status:string}> */
    public function listForOwner(string $sessionToken, string $profileId): array
    {
        $identity = $this->sessions->authenticate($sessionToken);
        if ($identity === null || $profileId === '') {
            throw new DomainException('Authentication is required.');
        }
        $query = $this->pdo->prepare(
            'SELECT w.id, w.starts_at_utc, w.ends_at_utc, w.status
             FROM booking_availability_windows w
             INNER JOIN companion_profiles p ON p.id = w.companion_profile_id
             WHERE p.id = :profile AND p.owner_user_id = :owner
             ORDER BY w.starts_at_utc, w.id'
        );
        $query->execute(['profile' => $profileId, 'owner' => $identity->userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function close(string $sessionToken, string $windowId): void
    {
        $identity = $this->sessions->authenticate($sessionToken);
        if ($identity === null || $windowId === '') {
            throw new DomainException('Authentication is required.');
        }
        $reference = $this->pdo->prepare(
            'SELECT companion_profile_id FROM booking_availability_windows WHERE id = :id LIMIT 1'
        );
        $reference->execute(['id' => $windowId]);
        $profileId = $reference->fetchColumn();
        if (!is_string($profileId)) {
            throw new DomainException('Availability window was not found.');
        }

        $this->pdo->beginTransaction();
        try {
            $profile = $this->pdo->prepare(
                'SELECT owner_user_id FROM companion_profiles WHERE id = :id FOR UPDATE'
            );
            $profile->execute(['id' => $profileId]);
            $owner = $profile->fetchColumn();
            if (!is_string($owner) || !hash_equals($owner, $identity->userId)) {
                throw new DomainException('Only the profile owner may close availability.');
            }
            $window = $this->pdo->prepare(
                'SELECT status FROM booking_availability_windows
                 WHERE id = :id AND companion_profile_id = :profile FOR UPDATE'
            );
            $window->execute(['id' => $windowId, 'profile' => $profileId]);
            if ($window->fetchColumn() !== 'OPEN') {
                throw new DomainException('Availability window is not open.');
            }
            $holds = $this->pdo->prepare(
                "SELECT 1 FROM booking_availability_holds
                 WHERE availability_window_id = :window
                   AND (status = 'CONFIRMED' OR (status = 'HELD' AND expires_at > UTC_TIMESTAMP()))
                 LIMIT 1 FOR UPDATE"
            );
            $holds->execute(['window' => $windowId]);
            if ($holds->fetchColumn() !== false) {
                throw new DomainException('Availability with an active reservation cannot be closed.');
            }
            $update = $this->pdo->prepare(
                "UPDATE booking_availability_windows SET status = 'CLOSED', updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = 'OPEN'"
            );
            $update->execute(['id' => $windowId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Availability window changed while closing.');
            }
            $audit = $this->pdo->prepare(
                "INSERT INTO security_events (user_id, event_code, context_json, created_at)
                 VALUES (:user, 'BOOKING_AVAILABILITY_WINDOW_CLOSED', :context, UTC_TIMESTAMP())"
            );
            $audit->execute([
                'user' => $identity->userId,
                'context' => json_encode(['window_id' => $windowId, 'profile_id' => $profileId], JSON_THROW_ON_ERROR),
            ]);
            $this->pdo->commit();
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
