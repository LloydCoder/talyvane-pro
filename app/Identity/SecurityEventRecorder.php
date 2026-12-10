<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use RuntimeException;

final class SecurityEventRecorder
{
    private string $key;

    public function __construct(private readonly PDO $pdo, string $applicationKey)
    {
        if (preg_match('/\A[a-f0-9]{64}\z/iD', $applicationKey) !== 1) {
            throw new RuntimeException('A valid application key is required for security event fingerprints.');
        }
        $this->key = hex2bin($applicationKey);
    }

    /** @param array<string, string|int|bool> $context */
    public function record(
        string $eventCode,
        ?string $userId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        array $context = [],
    ): void {
        if (preg_match('/\A[A-Z][A-Z0-9_]{2,63}\z/D', $eventCode) !== 1) {
            throw new RuntimeException('Invalid security event code.');
        }

        $safe = [];
        foreach ($context as $key => $value) {
            if (
                !in_array($key, ['reason_code', 'auth_level', 'method', 'attempts', 'scope_type'], true)
                || (!is_string($value) && !is_int($value) && !is_bool($value))
                || (is_string($value) && strlen($value) > 64)
            ) {
                continue;
            }
            $safe[$key] = $value;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO security_events
                (user_id, event_code, ip_fingerprint, user_agent_fingerprint, context_json, created_at)
             VALUES (:user_id, :event_code, :ip_fingerprint, :user_agent_fingerprint, :context_json, UTC_TIMESTAMP())'
        );
        $statement->execute([
            'user_id' => $userId,
            'event_code' => $eventCode,
            'ip_fingerprint' => $this->fingerprint($ipAddress),
            'user_agent_fingerprint' => $this->fingerprint($userAgent),
            'context_json' => $safe === [] ? null : json_encode($safe, JSON_THROW_ON_ERROR),
        ]);
    }

    private function fingerprint(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return hash_hmac('sha256', $value, $this->key);
    }
}
