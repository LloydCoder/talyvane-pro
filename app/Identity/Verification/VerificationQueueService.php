<?php

declare(strict_types=1);

namespace Talyvane\Identity\Verification;

use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class VerificationQueueService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /**
     * @return array{items:list<array<string,string|null>>,next_cursor:?array{created_at:string,id:string}}|null
     */
    public function queue(
        string $sessionToken,
        ?string $status = null,
        ?string $type = null,
        int $limit = 25,
        ?string $cursorCreatedAt = null,
        ?string $cursorId = null,
        ?int $now = null,
    ): ?array {
        $now ??= time();
        $limit = max(1, min(50, $limit));
        if (($status !== null && !in_array($status, ['PENDING', 'NEEDS_REVIEW'], true))
            || ($type !== null && !in_array($type, ['AGE', 'IDENTITY'], true))
            || (($cursorCreatedAt === null) !== ($cursorId === null))) {
            return null;
        }

        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null) {
            return null;
        }
        $globalAssign = $this->authorization->allows($actor->userId, 'verification.case.assign', [], $actor->authLevel);
        $globalReview = $this->authorization->allows($actor->userId, 'verification.review', [], $actor->authLevel);
        $global = $globalAssign || $globalReview;
        if (!$global) {
            $scope = $this->pdo->prepare(
                "SELECT COUNT(*) FROM user_roles ur
                 INNER JOIN roles r ON r.id=ur.role_id
                 WHERE ur.user_id=:user AND r.role_slug='verification_reviewer'
                   AND ur.scope_type='case' AND ur.scope_id IS NOT NULL"
            );
            $scope->execute(['user' => $actor->userId]);
            if ((int) $scope->fetchColumn() < 1) {
                return null;
            }
        }

        $conditions = ["c.status IN ('PENDING', 'NEEDS_REVIEW')"];
        $params = [];
        if ($status !== null) {
            $conditions[] = 'c.status=:status_filter';
            $params['status_filter'] = $status;
        }
        if ($type !== null) {
            $conditions[] = 'c.verification_type=:type_filter';
            $params['type_filter'] = $type;
        }
        if (!$global) {
            $conditions[] = 'c.assigned_reviewer_id=:assigned_reviewer';
            $params['assigned_reviewer'] = $actor->userId;
        }
        if ($cursorCreatedAt !== null && $cursorId !== null) {
            $conditions[] = '(c.created_at > :cursor_created OR (c.created_at = :cursor_created_equal AND c.id > :cursor_id))';
            $params['cursor_created'] = $cursorCreatedAt;
            $params['cursor_created_equal'] = $cursorCreatedAt;
            $params['cursor_id'] = $cursorId;
        }

        $sql = 'SELECT c.id, c.user_id, c.verification_type, c.status, c.provider,
                       c.created_at, c.updated_at, c.expires_at, c.assigned_reviewer_id, c.assigned_at
                FROM verification_cases c WHERE ' . implode(' AND ', $conditions)
            . ' ORDER BY c.created_at ASC, c.id ASC LIMIT :limit';
        $query = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $query->bindValue($key, $value);
        }
        $query->bindValue('limit', $limit + 1, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $items = [];
        foreach ($rows as $row) {
            $ownsCase = hash_equals($actor->userId, (string) $row['user_id']);
            $assignedToOther = is_string($row['assigned_reviewer_id'])
                && !hash_equals($row['assigned_reviewer_id'], $actor->userId);
            $canReview = !$ownsCase && !$assignedToOther && ($globalReview || $this->authorization->allows(
                $actor->userId,
                'verification.review',
                ['case_id' => (string) $row['id']],
                $actor->authLevel
            ));
            if (!$globalAssign && !$canReview) {
                continue;
            }
            $items[] = [
                'case_id' => (string) $row['id'],
                'user_id' => (string) $row['user_id'],
                'verification_type' => (string) $row['verification_type'],
                'status' => (string) $row['status'],
                'provider' => (string) $row['provider'],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
                'expires_at' => $row['expires_at'] === null ? null : (string) $row['expires_at'],
                'assigned_reviewer_id' => $row['assigned_reviewer_id'] === null ? null : (string) $row['assigned_reviewer_id'],
                'assigned_at' => $row['assigned_at'] === null ? null : (string) $row['assigned_at'],
                'can_review' => $canReview,
                'can_assign' => $globalAssign,
            ];
        }
        $last = $hasMore && $items !== [] ? $items[array_key_last($items)] : null;

        return [
            'items' => $items,
            'next_cursor' => $last === null ? null : [
                'created_at' => (string) $last['created_at'],
                'id' => (string) $last['case_id'],
            ],
        ];
    }

    public function requestAssignment(
        string $adminSessionToken,
        string $caseId,
        string $targetReviewerId,
        ?int $now = null,
    ): ?string {
        $now ??= time();
        $admin = $this->sessions->authenticate($adminSessionToken, $now);
        if ($admin === null || !$this->authorization->allows(
            $admin->userId,
            'verification.case.assign',
            [],
            $admin->authLevel
        ) || $admin->userId === $targetReviewerId) {
            return null;
        }

        $reviewer = $this->pdo->prepare(
            "SELECT u.id FROM users u
             WHERE u.id=:id AND u.status='ACTIVE' AND u.email_verified_at IS NOT NULL
               AND (EXISTS (SELECT 1 FROM mfa_methods m WHERE m.user_id=u.id AND m.status='ACTIVE')
                    OR EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_id=u.id AND w.revoked_at IS NULL))"
        );
        $reviewer->execute(['id' => $targetReviewerId]);
        if (!is_string($reviewer->fetchColumn())) {
            return null;
        }

        $this->pdo->beginTransaction();
        try {
            $case = $this->pdo->prepare(
                'SELECT user_id, status, assigned_reviewer_id FROM verification_cases WHERE id=:id FOR UPDATE'
            );
            $case->execute(['id' => $caseId]);
            $caseRow = $case->fetch();
            if (!is_array($caseRow) || !in_array($caseRow['status'], ['PENDING', 'NEEDS_REVIEW'], true)
                || hash_equals((string) $caseRow['user_id'], $targetReviewerId)
                || hash_equals((string) $caseRow['user_id'], $admin->userId)
                || $caseRow['assigned_reviewer_id'] === $targetReviewerId) {
                $this->pdo->rollBack();
                return null;
            }

            $pending = $this->pdo->prepare(
                "SELECT COUNT(*) FROM verification_assignment_requests WHERE case_id=:case AND status='PENDING'"
            );
            $pending->execute(['case' => $caseId]);
            if ((int) $pending->fetchColumn() > 0) {
                $this->pdo->rollBack();
                return null;
            }

            $id = self::uuid();
            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $insert = $this->pdo->prepare(
                "INSERT INTO verification_assignment_requests
                    (id, case_id, target_reviewer_id, requested_by, status, created_at)
                 VALUES (:id, :case, :target, :requester, 'PENDING', :created)"
            );
            $insert->execute([
                'id' => $id,
                'case' => $caseId,
                'target' => $targetReviewerId,
                'requester' => $admin->userId,
                'created' => $timestamp,
            ]);
            $this->event($caseId, $admin->userId, 'ASSIGNMENT_REQUESTED', 'REVIEWER_ASSIGNMENT_REQUESTED', $caseRow['status'], $timestamp);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function approveAssignment(string $adminSessionToken, string $requestId, ?int $now = null): bool
    {
        $now ??= time();
        $admin = $this->sessions->authenticate($adminSessionToken, $now);
        if ($admin === null || !$this->authorization->allows(
            $admin->userId,
            'verification.case.assign',
            [],
            $admin->authLevel
        )) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $request = $this->pdo->prepare(
                'SELECT case_id, target_reviewer_id, requested_by, status
                 FROM verification_assignment_requests WHERE id=:id FOR UPDATE'
            );
            $request->execute(['id' => $requestId]);
            $row = $request->fetch();
            if (!is_array($row) || $row['status'] !== 'PENDING'
                || $row['requested_by'] === $admin->userId
                || $row['target_reviewer_id'] === $admin->userId) {
                $this->pdo->rollBack();
                return false;
            }

            $case = $this->pdo->prepare(
                'SELECT user_id, status, assigned_reviewer_id FROM verification_cases WHERE id=:id FOR UPDATE'
            );
            $case->execute(['id' => $row['case_id']]);
            $caseRow = $case->fetch();
            if (!is_array($caseRow) || !in_array($caseRow['status'], ['PENDING', 'NEEDS_REVIEW'], true)
                || hash_equals((string) $caseRow['user_id'], $admin->userId)
                || hash_equals((string) $caseRow['user_id'], (string) $row['target_reviewer_id'])) {
                $this->pdo->rollBack();
                return false;
            }

            $reviewer = $this->pdo->prepare(
                "SELECT u.id FROM users u
                 WHERE u.id=:id AND u.status='ACTIVE' AND u.email_verified_at IS NOT NULL
                   AND (EXISTS (SELECT 1 FROM mfa_methods m WHERE m.user_id=u.id AND m.status='ACTIVE')
                        OR EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_id=u.id AND w.revoked_at IS NULL))"
            );
            $reviewer->execute(['id' => $row['target_reviewer_id']]);
            if (!is_string($reviewer->fetchColumn())) {
                $this->pdo->rollBack();
                return false;
            }

            $role = $this->pdo->prepare("SELECT id FROM roles WHERE role_slug='verification_reviewer' AND is_active=1");
            $role->execute();
            $roleId = $role->fetchColumn();
            if (!is_string($roleId) && !is_int($roleId)) {
                $this->pdo->rollBack();
                return false;
            }

            if (is_string($caseRow['assigned_reviewer_id']) && $caseRow['assigned_reviewer_id'] !== $row['target_reviewer_id']) {
                $revoke = $this->pdo->prepare(
                    "DELETE FROM user_roles WHERE user_id=:user AND role_id=:role AND scope_type='case' AND scope_id=:case"
                );
                $revoke->execute([
                    'user' => $caseRow['assigned_reviewer_id'],
                    'role' => $roleId,
                    'case' => $row['case_id'],
                ]);
            }

            $grant = $this->pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 VALUES (:user, :role, 'case', :case)
                 ON DUPLICATE KEY UPDATE scope_id=VALUES(scope_id)"
            );
            $grant->execute([
                'user' => $row['target_reviewer_id'],
                'role' => $roleId,
                'case' => $row['case_id'],
            ]);

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $updateCase = $this->pdo->prepare(
                'UPDATE verification_cases SET assigned_reviewer_id=:reviewer, assigned_at=:assigned WHERE id=:id'
            );
            $updateCase->execute([
                'reviewer' => $row['target_reviewer_id'],
                'assigned' => $timestamp,
                'id' => $row['case_id'],
            ]);
            $updateRequest = $this->pdo->prepare(
                "UPDATE verification_assignment_requests SET status='APPROVED', decided_by=:actor, decided_at=:decided
                 WHERE id=:id AND status='PENDING'"
            );
            $updateRequest->execute(['actor' => $admin->userId, 'decided' => $timestamp, 'id' => $requestId]);
            $this->event($row['case_id'], $admin->userId, 'ASSIGNMENT_APPROVED', 'REVIEWER_ASSIGNED', $caseRow['status'], $timestamp);
            $this->pdo->commit();
            return $updateRequest->rowCount() === 1;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function rejectAssignment(string $adminSessionToken, string $requestId, ?int $now = null): bool
    {
        $now ??= time();
        $admin = $this->sessions->authenticate($adminSessionToken, $now);
        if ($admin === null || !$this->authorization->allows(
            $admin->userId,
            'verification.case.assign',
            [],
            $admin->authLevel
        )) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT case_id, target_reviewer_id, requested_by, status FROM verification_assignment_requests WHERE id=:id FOR UPDATE'
            );
            $query->execute(['id' => $requestId]);
            $row = $query->fetch();
            if (!is_array($row) || $row['status'] !== 'PENDING' || $row['requested_by'] === $admin->userId || $row['target_reviewer_id'] === $admin->userId) {
                $this->pdo->rollBack();
                return false;
            }
            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE verification_assignment_requests SET status='REJECTED', decided_by=:actor, decided_at=:decided
                 WHERE id=:id AND status='PENDING'"
            );
            $update->execute(['actor' => $admin->userId, 'decided' => $timestamp, 'id' => $requestId]);
            $caseStatus = $this->pdo->prepare('SELECT status FROM verification_cases WHERE id=:id');
            $caseStatus->execute(['id' => $row['case_id']]);
            $status = $caseStatus->fetchColumn();
            $this->event($row['case_id'], $admin->userId, 'ASSIGNMENT_REJECTED', 'REVIEWER_ASSIGNMENT_REJECTED', is_string($status) ? $status : 'PENDING', $timestamp);
            $this->pdo->commit();
            return $update->rowCount() === 1;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array<string,string>>|null */
    public function pendingAssignmentRequests(string $adminSessionToken, int $limit = 25, ?int $now = null): ?array
    {
        $now ??= time();
        $admin = $this->sessions->authenticate($adminSessionToken, $now);
        if ($admin === null || !$this->authorization->allows(
            $admin->userId,
            'verification.case.assign',
            [],
            $admin->authLevel
        )) {
            return null;
        }
        $limit = max(1, min(50, $limit));
        $query = $this->pdo->prepare(
            "SELECT ar.id, ar.case_id, ar.target_reviewer_id, ar.requested_by, ar.created_at,
                    c.verification_type, c.status AS case_status
             FROM verification_assignment_requests ar
             INNER JOIN verification_cases c ON c.id=ar.case_id
             WHERE ar.status='PENDING' ORDER BY ar.created_at ASC LIMIT :limit"
        );
        $query->bindValue('limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $items = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'request_id' => (string) $row['id'],
                'case_id' => (string) $row['case_id'],
                'target_reviewer_id' => (string) $row['target_reviewer_id'],
                'requested_by' => (string) $row['requested_by'],
                'created_at' => (string) $row['created_at'],
                'verification_type' => (string) $row['verification_type'],
                'case_status' => (string) $row['case_status'],
            ];
        }
        return $items;
    }

    private function event(string $caseId, string $actorId, string $eventType, string $reason, string $status, string $timestamp): void
    {
        $event = $this->pdo->prepare(
            'INSERT INTO verification_events
                (case_id, actor_type, actor_user_id, event_type, previous_status, new_status, reason_code, created_at)
             VALUES (:case, :actor_type, :actor, :event, :previous, :new, :reason, :created)'
        );
        $event->execute([
            'case' => $caseId,
            'actor_type' => 'STAFF',
            'actor' => $actorId,
            'event' => $eventType,
            'previous' => $status,
            'new' => $status,
            'reason' => $reason,
            'created' => $timestamp,
        ]);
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
