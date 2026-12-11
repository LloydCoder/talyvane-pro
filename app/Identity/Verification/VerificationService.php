<?php

declare(strict_types=1);

namespace Talyvane\Identity\Verification;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class VerificationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly SessionService $sessions,
        private readonly VerificationPolicy $policy = new VerificationPolicy(),
    ) {
    }

    public function createCase(string $userId, string $type, string $provider): string
    {
        if (!in_array($type, ['AGE', 'IDENTITY'], true) || preg_match('/\A[a-zA-Z0-9._-]{2,80}\z/D', $provider) !== 1) {
            throw new \InvalidArgumentException('Invalid verification case type or provider.');
        }

        $id = self::uuid();
        $statement = $this->pdo->prepare(
            "INSERT INTO verification_cases
                (id, user_id, verification_type, status, provider, created_at, updated_at)
             VALUES (:id, :user_id, :type, 'PENDING', :provider, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        );
        $statement->execute(['id' => $id, 'user_id' => $userId, 'type' => $type, 'provider' => $provider]);

        return $id;
    }

    public function applyProviderWebhook(
        string $expectedCaseId,
        string $expectedProvider,
        string $rawBody,
        string $signatureHeader,
        string $webhookSecret,
        ?int $now = null,
    ): bool {
        $now ??= time();
        if (!HmacWebhookVerifier::verify($rawBody, $signatureHeader, $webhookSecret, $now)) {
            return false;
        }

        try {
            $payload = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }

        if (
            !is_array($payload)
            || ($payload['case_id'] ?? null) !== $expectedCaseId
            || ($payload['provider'] ?? null) !== $expectedProvider
            || !is_string($payload['event_id'] ?? null)
            || !is_string($payload['status'] ?? null)
        ) {
            return false;
        }

        $assurance = $payload['assurance_level'] ?? null;
        $expiresAt = $payload['expires_at'] ?? null;
        if (($assurance !== null && !is_string($assurance)) || ($expiresAt !== null && !is_string($expiresAt))) {
            return false;
        }

        return $this->applyVerifiedProviderResult(
            $expectedCaseId,
            $expectedProvider,
            $payload['event_id'],
            $payload['status'],
            $assurance,
            $expiresAt,
            hash('sha256', $rawBody),
            $now
        );
    }

    private function applyVerifiedProviderResult(

        string $caseId,
        string $provider,
        string $eventId,
        string $status,
        ?string $assuranceLevel,
        ?string $expiresAt,
        string $payloadHash,
        ?int $now = null,
    ): bool {
        if (
            preg_match('/\A[a-f0-9]{64}\z/D', $payloadHash) !== 1
            || preg_match('/\A[A-Za-z0-9._:-]{1,190}\z/D', $eventId) !== 1
            || !in_array($status, ['PASSED', 'FAILED', 'NEEDS_REVIEW', 'REVOKED'], true)
        ) {
            return false;
        }

        if ($status === 'PASSED') {
            if ($expiresAt === null) {
                return false;
            }
            try {
                if (new DateTimeImmutable($expiresAt, new DateTimeZone('UTC')) <= new DateTimeImmutable('@' . ($now ?? time()))) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }

        $now ??= time();
        $this->pdo->beginTransaction();

        try {
            $event = $this->pdo->prepare(
                'INSERT INTO verification_webhook_events (provider, provider_event_id, payload_hash, processed_at)
                 VALUES (:provider, :event_id, :payload_hash, UTC_TIMESTAMP())'
            );
            try {
                $event->execute([
                    'provider' => $provider,
                    'event_id' => $eventId,
                    'payload_hash' => $payloadHash,
                ]);
            } catch (\PDOException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    $this->pdo->rollBack();
                    return false;
                }
                throw $exception;
            }

            $query = $this->pdo->prepare('SELECT user_id, verification_type, provider, status, assigned_reviewer_id FROM verification_cases WHERE id = :id FOR UPDATE');
            $query->execute(['id' => $caseId]);
            $case = $query->fetch();
            if (!is_array($case) || !hash_equals((string) $case['provider'], $provider)) {
                $this->pdo->rollBack();
                return false;
            }

            $current = (string) $case['status'];
            $allowed = match ($current) {
                'PENDING' => ['PASSED', 'FAILED', 'NEEDS_REVIEW'],
                'NEEDS_REVIEW' => ['PASSED', 'FAILED', 'REVOKED'],
                'PASSED' => ['REVOKED'],
                default => [],
            };
            if (!in_array($status, $allowed, true)) {
                $this->pdo->rollBack();
                return false;
            }

            $update = $this->pdo->prepare(
                'UPDATE verification_cases SET status = :status, assurance_level = :assurance_level,
                    expires_at = :expires_at, provider_reference_hash = :provider_reference_hash, updated_at = :updated_at
                 WHERE id = :id'
            );
            $update->execute([
                'status' => $status,
                'assurance_level' => $assuranceLevel,
                'expires_at' => $status === 'PASSED' ? $expiresAt : null,
                'provider_reference_hash' => hash('sha256', $eventId),
                'updated_at' => gmdate('Y-m-d H:i:s', $now),
                'id' => $caseId,
            ]);

            if (is_string($case['assigned_reviewer_id'] ?? null)) {
                $revokeRole = $this->pdo->prepare(
                    "DELETE FROM user_roles WHERE user_id=:user
                     AND role_id=(SELECT id FROM roles WHERE role_slug='verification_reviewer')
                     AND scope_type='case' AND scope_id=:case"
                );
                $revokeRole->execute([
                    'user' => $case['assigned_reviewer_id'],
                    'case' => $caseId,
                ]);
            }

            $audit = $this->pdo->prepare(
                'INSERT INTO verification_events
                    (case_id, actor_type, event_type, previous_status, new_status, reason_code, created_at)
                 VALUES (:case_id, :actor_type, :event_type, :previous_status, :new_status, :reason_code, :created_at)'
            );
            $audit->execute([
                'case_id' => $caseId,
                'actor_type' => 'PROVIDER',
                'event_type' => 'PROVIDER_RESULT',
                'previous_status' => $current,
                'new_status' => $status,
                'reason_code' => 'PROVIDER_ASSERTION',
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]);

            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function recordManualDecision(
        string $caseId,
        string $reviewerSessionToken,
        string $decision,
        string $reasonCode,
        ?string $expiresAt = null,
        ?int $now = null,
    ): bool {
        if (
            !in_array($decision, ['PASSED', 'FAILED', 'NEEDS_REVIEW'], true)
            || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1
        ) {
            return false;
        }

        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            // Session validation and case mutation share a transaction, closing the revoke race.
            $reviewer = $this->sessions->authenticate($reviewerSessionToken, $now);
            if ($reviewer === null) {
                $this->pdo->rollBack();
                return false;
            }
            $reviewerId = $reviewer->userId;
            $resource = ['case_id' => $caseId];
            if (!$this->authorization->allows($reviewerId, 'verification.review', $resource, $reviewer->authLevel)) {
                $this->pdo->rollBack();
                return false;
            }

            $query = $this->pdo->prepare('SELECT user_id, status, assigned_reviewer_id FROM verification_cases WHERE id = :id FOR UPDATE');
            $query->execute(['id' => $caseId]);
            $caseRow = $query->fetch();
            if (!is_array($caseRow) || !in_array($caseRow['status'], ['PENDING', 'NEEDS_REVIEW'], true)
                || hash_equals((string) $caseRow['user_id'], $reviewerId)) {
                $this->pdo->rollBack();
                return false;
            }
            $current = (string) $caseRow['status'];
            if (is_string($caseRow['assigned_reviewer_id'])
                && $caseRow['assigned_reviewer_id'] !== $reviewerId
                && !$this->authorization->allows($reviewerId, 'verification.review', [], $reviewer->authLevel)) {
                $this->pdo->rollBack();
                return false;
            }

            if ($decision === 'PASSED' && !$this->policy->isEligible('PASSED', $expiresAt, new DateTimeImmutable('@' . $now))) {
                $this->pdo->rollBack();
                return false;
            }

            $update = $this->pdo->prepare(
                'UPDATE verification_cases SET status = :status, expires_at = :expires_at,
                    reviewed_by = :reviewer_id, updated_at = :updated_at WHERE id = :id'
            );
            $update->execute([
                'status' => $decision,
                'expires_at' => $decision === 'PASSED' ? $expiresAt : null,
                'reviewer_id' => $reviewerId,
                'updated_at' => gmdate('Y-m-d H:i:s', $now),
                'id' => $caseId,
            ]);

            $audit = $this->pdo->prepare(
                'INSERT INTO verification_events
                    (case_id, actor_type, actor_user_id, event_type, previous_status, new_status, reason_code, created_at)
                 VALUES (:case_id, :actor_type, :actor_user_id, :event_type, :previous_status, :new_status, :reason_code, :created_at)'
            );
            $audit->execute([
                'case_id' => $caseId,
                'actor_type' => 'STAFF',
                'actor_user_id' => $reviewerId,
                'event_type' => 'MANUAL_REVIEW',
                'previous_status' => $current,
                'new_status' => $decision,
                'reason_code' => $reasonCode,
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]);

            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function hasCurrentAgePass(string $userId, ?int $now = null): bool
    {
        $query = $this->pdo->prepare(
            "SELECT status, expires_at FROM verification_cases
             WHERE user_id = :user_id AND verification_type = 'AGE'
             ORDER BY created_at DESC, id DESC LIMIT 1"
        );
        $query->execute(['user_id' => $userId]);
        $row = $query->fetch();
        if (!is_array($row) || $row['expires_at'] === null) {
            return false;
        }

        return $this->policy->isEligible(
            (string) $row['status'],
            (string) $row['expires_at'],
            new DateTimeImmutable('@' . ($now ?? time()))
        );
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
