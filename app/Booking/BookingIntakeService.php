<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Talyvane\Identity\Session\SessionService;

final class BookingIntakeService
{
    private const PRIVATE_FIELDS = [
        'contact_name',
        'contact_email',
        'contact_phone',
        'meeting_address',
        'itinerary',
        'special_requirements',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly BookingRepository $bookings,
        private readonly PrivatePayloadCipher $cipher,
    ) {
    }

    public function createDraft(
        string $sessionToken,
        string $serviceCode,
        string $jurisdictionCode,
        string $timezoneName,
        string $idempotencyKey,
        ?string $privatePayloadJson,
    ): string {
        $identity = $this->sessions->authenticate($sessionToken);
        if ($identity === null || $idempotencyKey === '' || strlen($idempotencyKey) > 200) {
            throw new DomainException('An authenticated client and idempotency key are required.');
        }

        $clientRole = $this->pdo->prepare(
            "SELECT 1 FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :user AND r.role_slug = 'client' AND r.is_active = 1
             LIMIT 1"
        );
        $clientRole->execute(['user' => $identity->userId]);
        if ($clientRole->fetchColumn() === false) {
            throw new DomainException('Only an authenticated client can create a booking enquiry.');
        }

        $canonicalPayload = $this->canonicalizePrivatePayload($privatePayloadJson);
        $bookingId = self::uuidV4();
        $encrypted = $canonicalPayload === null
            ? null
            : $this->cipher->encrypt($canonicalPayload, $bookingId);
        $fingerprint = $this->cipher->fingerprint($canonicalPayload ?? '');

        return $this->bookings->createDraft(
            $identity->userId,
            $serviceCode,
            strtoupper($jurisdictionCode),
            $timezoneName,
            $idempotencyKey,
            $encrypted['ciphertext'] ?? null,
            $encrypted['key_version'] ?? null,
            $bookingId,
            $fingerprint
        );
    }

    private function canonicalizePrivatePayload(?string $payload): ?string
    {
        if ($payload === null || trim($payload) === '') {
            return null;
        }
        if (strlen($payload) > 16384) {
            throw new DomainException('Private booking details exceed the permitted size.');
        }

        try {
            $decoded = json_decode($payload, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('Private booking details must be valid JSON.');
        }
        if (!$decoded instanceof \stdClass) {
            throw new DomainException('Private booking details must be a JSON object.');
        }

        $fields = get_object_vars($decoded);
        foreach ($fields as $key => $value) {
            if (!in_array($key, self::PRIVATE_FIELDS, true)
                || !is_string($value) || strlen($value) > 4096) {
                throw new DomainException('Private booking details contain an unsupported field or value.');
            }
        }

        return json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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
