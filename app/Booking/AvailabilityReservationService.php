<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;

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
    ): string {
        $start = self::utc($startsAtUtc);
        $end = self::utc($endsAtUtc);
        $expiry = self::utc($expiresAtUtc);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($start >= $end || $expiry <= $now) {
            throw new DomainException('Availability interval or hold expiry is invalid.');
        }

        $this->pdo->beginTransaction();
        try {
            $bookingQuery = $this->pdo->prepare(
                'SELECT id, client_user_id, companion_profile_id, status
                 FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || $booking['status'] !== 'ACCEPTED'
                || !is_string($booking['companion_profile_id'])) {
                throw new DomainException('Only an accepted request with a selected companion can reserve availability.');
            }
            if (!$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $booking['client_user_id']],
                2
            )) {
                throw new DomainException('Concierge is not authorized to reserve this booking.');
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

            $profileLock = $this->pdo->prepare('SELECT id FROM companion_profiles WHERE id = :id FOR UPDATE');
            $profileLock->execute(['id' => $booking['companion_profile_id']]);
            if ($profileLock->fetchColumn() === false) {
                throw new DomainException('Companion profile is unavailable.');
            }

            $overlap = $this->pdo->prepare(
                "SELECT h.id
                 FROM booking_availability_holds h
                 INNER JOIN booking_availability_windows w ON w.id = h.availability_window_id
                 WHERE w.companion_profile_id = :profile
                   AND h.status IN ('HELD', 'CONFIRMED')
                   AND h.expires_at > :now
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
            $this->pdo->commit();
            return $holdId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function confirm(string $holdId, string $conciergeUserId): void
    {
        $this->setStatus($holdId, $conciergeUserId, 'CONFIRMED');
    }

    public function release(string $holdId, string $conciergeUserId): void
    {
        $this->setStatus($holdId, $conciergeUserId, 'RELEASED');
    }

    private function setStatus(string $holdId, string $conciergeUserId, string $status): void
    {
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT h.id, h.status, h.expires_at, b.client_user_id
                 FROM booking_availability_holds h
                 INNER JOIN booking_requests b ON b.id = h.booking_id
                 WHERE h.id = :id FOR UPDATE'
            );
            $query->execute(['id' => $holdId]);
            $hold = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($hold) || $hold['status'] !== 'HELD') {
                throw new DomainException('Availability hold is not active.');
            }
            if (!$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $hold['client_user_id']],
                2
            )) {
                throw new DomainException('Concierge is not authorized to change this hold.');
            }
            if ($status === 'CONFIRMED'
                && new DateTimeImmutable((string) $hold['expires_at'], new DateTimeZone('UTC'))
                    <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
                throw new DomainException('Availability hold has expired.');
            }
            $update = $this->pdo->prepare('UPDATE booking_availability_holds SET status = :status WHERE id = :id');
            $update->execute(['status' => $status, 'id' => $holdId]);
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
