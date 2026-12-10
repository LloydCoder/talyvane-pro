<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Session\SessionService;

final class AccountLifecycleService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
    ) {
    }

    public function transition(string $userId, AccountStatus $next, string $reasonCode, ?int $now = null): bool
    {
        if ($userId === '' || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1 || $next === AccountStatus::DELETED) {
            return false;
        }

        $now ??= time();
        $this->pdo->beginTransaction();

        try {
            $query = $this->pdo->prepare('SELECT status FROM users WHERE id = :id FOR UPDATE');
            $query->execute(['id' => $userId]);
            $currentValue = $query->fetchColumn();
            if (!is_string($currentValue)) {
                $this->pdo->rollBack();
                return false;
            }

            try {
                $current = AccountStatus::from($currentValue);
            } catch (\ValueError) {
                $this->pdo->rollBack();
                return false;
            }

            if (!$current->canTransitionTo($next)) {
                $this->pdo->rollBack();
                return false;
            }

            $date = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare('UPDATE users SET status = :status, updated_at = :updated_at WHERE id = :id');
            $update->execute(['status' => $next->value, 'updated_at' => $date, 'id' => $userId]);

            if ($next !== AccountStatus::ACTIVE) {
                $this->sessions->revokeAllForUser($userId, $now);
                $tokens = $this->pdo->prepare(
                    'UPDATE identity_tokens SET consumed_at = :consumed_at
                     WHERE user_id = :user_id AND consumed_at IS NULL'
                );
                $tokens->execute(['consumed_at' => $date, 'user_id' => $userId]);
            }

            $metadata = json_encode([
                'from' => $current->value,
                'to' => $next->value,
                'reason_code' => $reasonCode,
            ], JSON_THROW_ON_ERROR);
            $event = $this->pdo->prepare(
                'INSERT INTO security_events (user_id, event_code, context_json, created_at)
                 VALUES (:user_id, :event_code, :context_json, :created_at)'
            );
            $event->execute([
                'user_id' => $userId,
                'event_code' => 'ACCOUNT_STATUS_CHANGED',
                'context_json' => $metadata,
                'created_at' => $date,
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
}
