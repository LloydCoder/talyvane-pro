<?php

declare(strict_types=1);

namespace Talyvane\Admin\Dashboard;

use PDO;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class AdminDashboardService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /**
     * Returns aggregate-only metrics to a live, MFA-authenticated global administrator.
     *
     * @return array{
     *   account_statuses: array<string, int>,
     *   verification_statuses: array<string, int>,
     *   security_events_24h: int,
     *   active_sessions: int
     * }|null
     */
    public function overview(string $sessionToken, ?int $now = null): ?array
    {
        $now ??= time();
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null || $identity->authLevel < 2
            || !$this->authorization->allows($identity->userId, 'platform.settings.manage', [], $identity->authLevel)) {
            return null;
        }

        $accountStatuses = $this->countStatuses(
            'SELECT status, COUNT(*) AS total FROM users GROUP BY status',
            ['ACTIVE', 'PENDING_EMAIL', 'SUSPENDED', 'DISABLED', 'DELETION_PENDING']
        );
        $verificationStatuses = $this->countStatuses(
            'SELECT status, COUNT(*) AS total FROM verification_cases GROUP BY status',
            ['PENDING', 'NEEDS_REVIEW', 'PASSED', 'FAILED', 'REVOKED', 'EXPIRED']
        );

        $events = $this->pdo->prepare(
            'SELECT COUNT(*) FROM security_events WHERE created_at >= :since'
        );
        $events->execute(['since' => gmdate('Y-m-d H:i:s', $now - 86400)]);

        $sessions = $this->pdo->prepare(
            'SELECT COUNT(*) FROM auth_sessions
             WHERE revoked_at IS NULL AND expires_at > :now'
        );
        $sessions->execute(['now' => gmdate('Y-m-d H:i:s', $now)]);

        return [
            'account_statuses' => $accountStatuses,
            'verification_statuses' => $verificationStatuses,
            'security_events_24h' => (int) $events->fetchColumn(),
            'active_sessions' => (int) $sessions->fetchColumn(),
        ];
    }

    /** @param list<string> $allowedStatuses
     *  @return array<string, int>
     */
    private function countStatuses(string $sql, array $allowedStatuses): array
    {
        $counts = array_fill_keys($allowedStatuses, 0);
        $statement = $this->pdo->query($sql);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = $row['status'] ?? null;
            if (is_string($status) && array_key_exists($status, $counts)) {
                $counts[$status] = max(0, (int) ($row['total'] ?? 0));
            }
        }

        return $counts;
    }
}
