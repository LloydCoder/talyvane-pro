<?php

declare(strict_types=1);

namespace Talyvane\Identity\Authorization;

use PDO;
use Talyvane\Booking\BookingParticipantEligibility;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Session\SessionService;

final class RoleAssignmentService
{
    private const DUAL_CONTROL_ROLES = [
        'agency_manager',
        'concierge_operator',
        'verification_reviewer',
        'safety_reviewer',
        'finance_operator',
        'security_administrator',
        'market_policy_manager',
        'market_policy_approver',
        'market_policy_auditor',
        'market_price_manager',
        'super_admin',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly SessionService $sessions,
    ) {
    }

    public function assign(
        string $actorSessionToken,
        string $targetUserId,
        string $roleSlug,
        string $scopeType,
        ?string $scopeId,
        ?string $secondApproverSessionToken = null,
        ?int $now = null,
    ): void {
        $now ??= time();
        if ($targetUserId === '' || !in_array($scopeType, ['global', 'own', 'agency', 'case', 'booking'], true)) {
            throw new RuntimeException('Role assignment target or scope is invalid.');
        }
        if (($scopeType === 'global' || $scopeType === 'own') && $scopeId !== null) {
            throw new RuntimeException('Global and own scopes must not carry a scope identifier.');
        }
        if (in_array($scopeType, ['agency', 'case', 'booking'], true) && ($scopeId === null || $scopeId === '')) {
            throw new RuntimeException('Scoped role assignment requires a scope identifier.');
        }

        $this->pdo->beginTransaction();
        try {
            // Authenticate and authorize inside the same transaction as the grant.
            // SessionService's activity update locks the live session row until commit.
            $actor = $this->sessions->authenticate($actorSessionToken, $now);
            if ($actor === null) {
                throw new RuntimeException('Role assignment requires an authenticated administrator session with sufficient assurance.');
            }
            if ($actor->userId === $targetUserId) {
                throw new RuntimeException('An administrator cannot grant a role to their own account.');
            }
            $actorId = $actor->userId;
            if (!$this->authorization->allows($actorId, 'user.roles.manage', ['owner_id' => $targetUserId], $actor->authLevel)) {
                throw new RuntimeException('Role assignment permission denied.');
            }

            if ($scopeType === 'booking' && in_array($roleSlug, ['concierge_operator', 'safety_reviewer'], true)) {
                (new BookingParticipantEligibility($this->pdo))
                    ->assertNotBookingParticipant($scopeId, $targetUserId);
            }
            if ($scopeType === 'case' && $roleSlug === 'verification_reviewer') {
                $case = $this->pdo->prepare('SELECT user_id FROM verification_cases WHERE id = :case_id LIMIT 1 FOR UPDATE');
                $case->execute(['case_id' => $scopeId]);
                $caseOwnerId = $case->fetchColumn();
                if (!is_string($caseOwnerId)) {
                    throw new RuntimeException('The verification case scope does not exist.');
                }
                if (hash_equals($caseOwnerId, $targetUserId)) {
                    throw new RuntimeException('A verification case owner cannot receive a reviewer role for their own case.');
                }
            }
            if (in_array($roleSlug, [
                'verification_reviewer',
                'market_policy_manager',
                'market_policy_approver',
                'market_policy_auditor',
                'market_price_manager',
            ], true)) {
                $targetMfa = $this->pdo->prepare(
                    "SELECT u.id FROM users u
                     WHERE u.id = :target AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                       AND (
                         EXISTS (SELECT 1 FROM mfa_methods m WHERE m.user_id = u.id AND m.status = 'ACTIVE')
                         OR EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_id = u.id AND w.revoked_at IS NULL)
                       )
                     LIMIT 1"
                );
                $targetMfa->execute(['target' => $targetUserId]);
                if (!is_string($targetMfa->fetchColumn())) {
                    throw new RuntimeException('Privileged reviewers and market operators must have an active MFA factor before assignment.');
                }
            }

            $secondApproverId = null;
            $secondApprover = null;
            if ($secondApproverSessionToken !== null) {
                $secondApprover = $this->sessions->authenticate($secondApproverSessionToken, $now);
                $secondApproverId = $secondApprover?->userId;
            }

            if (in_array($roleSlug, self::DUAL_CONTROL_ROLES, true)) {
                if (
                    $secondApprover === null
                    || $secondApproverId === $actorId
                    || $secondApproverId === $targetUserId
                    || !$this->authorization->allows($secondApproverId, 'user.roles.manage', ['owner_id' => $targetUserId], $secondApprover->authLevel)
                ) {
                    throw new RuntimeException('This privileged role requires an independent second approver.');
                }
            }

            $statement = $this->pdo->prepare(
                'INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 SELECT :target_user_id, r.id, :scope_type, :scope_id FROM roles r
                 INNER JOIN users u ON u.id = :target_user_id2 AND u.status = :active AND u.email_verified_at IS NOT NULL
                 WHERE r.role_slug = :role_slug AND r.is_active = 1'
            );
            $statement->execute([
                'target_user_id' => $targetUserId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'target_user_id2' => $targetUserId,
                'active' => 'ACTIVE',
                'role_slug' => $roleSlug,
            ]);

            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Role assignment could not be created.');
            }

            $metadata = json_encode([
                'actor_id' => $actorId,
                'role_slug' => $roleSlug,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'second_approver_id' => $secondApproverId,
            ], JSON_THROW_ON_ERROR);
            $audit = $this->pdo->prepare(
                'INSERT INTO security_events (user_id, event_code, context_json, created_at)
                 VALUES (:user_id, :event_code, :context_json, UTC_TIMESTAMP())'
            );
            $audit->execute([
                'user_id' => $targetUserId,
                'event_code' => 'ROLE_ASSIGNED',
                'context_json' => $metadata,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
