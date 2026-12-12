<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyLifecycleService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'jurisdiction policy lifecycle enforces MFA dual control versioning and append-only events' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        $uuid = static function (): string {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
            $hex = bin2hex($bytes);
            return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
        };

        $creator = $uuid();
        $reviewer = $uuid();
        $tokens = [];
        $policyIds = [];
        $now = time();
        $date = gmdate('Y-m-d H:i:s', $now);
        $insertUser = $pdo->prepare(
            "INSERT INTO users (id,email,email_normalized,password_hash,status,email_verified_at,created_at,updated_at)
             VALUES (:id,:email,:normalized,:password,'ACTIVE',:verified,:created,:updated)"
        );
        try {
            foreach ([[$creator, 'policy-creator'], [$reviewer, 'policy-reviewer']] as [$id, $label]) {
                $email = $label . '-' . bin2hex(random_bytes(5)) . '@example.test';
                $insertUser->execute([
                    'id' => $id, 'email' => $email, 'normalized' => strtolower($email),
                    'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    'verified' => $date, 'created' => $date, 'updated' => $date,
                ]);
                $role = $pdo->prepare(
                    "INSERT INTO user_roles (user_id,role_id,scope_type,scope_id)
                     SELECT :user_id,id,'global',NULL FROM roles WHERE role_slug='super_admin'"
                );
                $role->execute(['user_id' => $id]);
                if ($role->rowCount() !== 1) {
                    throw new RuntimeException('The super administrator fixture role was not available.');
                }
                $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $tokens[$id] = $token;
                $sessionId = $uuid();
                $pdo->prepare(
                    'INSERT INTO auth_sessions
                     (id,user_id,token_hash,csrf_hash,auth_level,created_at,last_activity_at,expires_at)
                     VALUES (:id,:user,:token_hash,:csrf_hash,2,:created,:activity,:expires)'
                )->execute([
                    'id' => $sessionId, 'user' => $id, 'token_hash' => hash('sha256', $token),
                    'csrf_hash' => hash('sha256', bin2hex(random_bytes(32))),
                    'created' => $date, 'activity' => $date, 'expires' => gmdate('Y-m-d H:i:s', $now + 3600),
                ]);
            }

            $pdo->prepare(
                "INSERT INTO reference_countries
                 (country_code,alpha3_code,numeric_code,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                 VALUES ('NG','NGA','566',1,'test-fixture','https://example.test/countries',:checksum,'Synthetic fixture only',:imported)"
            )->execute(['checksum' => str_repeat('a', 64), 'imported' => $date]);

            $lifecycle = new JurisdictionPolicyLifecycleService(
                $pdo,
                new SessionService($pdo),
                new AuthorizationService($pdo),
            );
            $evaluator = new JurisdictionPolicyService($pdo);
            $starts = gmdate('Y-m-d H:i:s', $now - 60);
            $expires = gmdate('Y-m-d H:i:s', $now + 86400);

            $first = $lifecycle->createDraft(
                $tokens[$creator], 'NG', 'COUNTRY', 'BOOKING', $starts, null,
                'controlled://legal-review/ng/booking/v1', $expires, 'Initial legal review record', $now
            );
            $policyIds[] = $first;
            $lifecycle->submitForReview($tokens[$creator], $first, 'Evidence package submitted', $now + 1);

            $selfApprovalRejected = false;
            try {
                $lifecycle->approve($tokens[$creator], $first, 'Attempted self approval', $now + 2);
            } catch (DomainException) {
                $selfApprovalRejected = true;
            }
            if (!$selfApprovalRejected) {
                throw new RuntimeException('The policy creator must not approve their own policy.');
            }

            $lifecycle->approve($tokens[$reviewer], $first, 'Independent legal approval', $now + 3);
            $firstDecision = $evaluator->evaluate('NG', 'BOOKING', new DateTimeImmutable('@' . ($now + 4)));
            if ($firstDecision['allowed'] !== true || $firstDecision['policy_id'] !== $first) {
                throw new RuntimeException('A valid independently approved policy should authorize only its exact scope.');
            }

            $second = $lifecycle->createDraft(
                $tokens[$creator], 'NG', 'COUNTRY', 'BOOKING', $starts, null,
                'controlled://legal-review/ng/booking/v2', $expires, 'Updated legal review record', $now + 5
            );
            $policyIds[] = $second;
            $lifecycle->submitForReview($tokens[$creator], $second, 'Updated evidence package submitted', $now + 6);
            $lifecycle->approve($tokens[$reviewer], $second, 'Approve replacement policy', $now + 7);
            $secondDecision = $evaluator->evaluate('NG', 'BOOKING', new DateTimeImmutable('@' . ($now + 8)));
            if ($secondDecision['allowed'] !== true || $secondDecision['policy_id'] !== $second
                || (int) $secondDecision['policy_version'] !== 2) {
                throw new RuntimeException('Approving a replacement must supersede the prior version atomically.');
            }

            $lifecycle->suspend($tokens[$reviewer], $second, 'New regulatory restriction received', $now + 9);
            if ($evaluator->evaluate('NG', 'BOOKING', new DateTimeImmutable('@' . ($now + 10)))['allowed'] !== false) {
                throw new RuntimeException('A suspended policy must immediately deny authorization.');
            }

            $expiring = $lifecycle->createDraft(
                $tokens[$creator], 'NG', 'COUNTRY', 'AGE_ASSURANCE',
                gmdate('Y-m-d H:i:s', $now - 60), gmdate('Y-m-d H:i:s', $now + 60),
                'controlled://legal-review/ng/age/v1', $expires, 'Time-bounded age assurance approval', $now + 11
            );
            $policyIds[] = $expiring;
            $lifecycle->submitForReview($tokens[$creator], $expiring, 'Submit age assurance policy', $now + 12);
            $lifecycle->approve($tokens[$reviewer], $expiring, 'Approve age assurance policy', $now + 13);
            if ($evaluator->evaluate('NG', 'AGE_ASSURANCE', new DateTimeImmutable('@' . ($now + 14)))['allowed'] !== true) {
                throw new RuntimeException('A current approved policy should allow before its effective end.');
            }
            $lifecycle->expire($tokens[$reviewer], $expiring, 'Effective window elapsed', $now + 120);
            if ($evaluator->evaluate('NG', 'AGE_ASSURANCE', new DateTimeImmutable('@' . ($now + 121)))['allowed'] !== false) {
                throw new RuntimeException('An expired policy must deny even after its status is transitioned.');
            }

            $events = $pdo->prepare('SELECT event_code FROM jurisdiction_policy_events WHERE policy_id = :id ORDER BY event_sequence');
            $events->execute(['id' => $first]);
            $firstEvents = array_column($events->fetchAll(PDO::FETCH_ASSOC), 'event_code');
            if ($firstEvents !== ['DRAFT_CREATED', 'SUBMITTED_FOR_REVIEW', 'APPROVED', 'SUPERSEDED']) {
                throw new RuntimeException('Policy lifecycle events must be complete and sequence ordered.');
            }
            $events->execute(['id' => $second]);
            $secondEvents = array_column($events->fetchAll(PDO::FETCH_ASSOC), 'event_code');
            if ($secondEvents !== ['DRAFT_CREATED', 'SUBMITTED_FOR_REVIEW', 'APPROVED', 'SUSPENDED']) {
                throw new RuntimeException('Replacement policy lifecycle events must be complete and sequence ordered.');
            }
            $events->execute(['id' => $expiring]);
            $expiryEvents = array_column($events->fetchAll(PDO::FETCH_ASSOC), 'event_code');
            if ($expiryEvents !== ['DRAFT_CREATED', 'SUBMITTED_FOR_REVIEW', 'APPROVED', 'EXPIRED']) {
                throw new RuntimeException('Policy expiry must be recorded as an append-only lifecycle event.');
            }
        } finally {
            if ($policyIds !== []) {
                $deleteEvents = $pdo->prepare('DELETE FROM jurisdiction_policy_events WHERE policy_id = :id');
                $deletePolicies = $pdo->prepare('DELETE FROM jurisdiction_service_policies WHERE id = :id');
                foreach ($policyIds as $id) {
                    $deleteEvents->execute(['id' => $id]);
                    $deletePolicies->execute(['id' => $id]);
                }
            }
            $deleteActorEvents = $pdo->prepare('DELETE FROM jurisdiction_policy_events WHERE actor_user_id IN (:creator, :reviewer)');
            $deleteActorEvents->execute(['creator' => $creator, 'reviewer' => $reviewer]);
            $deleteActorPolicies = $pdo->prepare(
                'DELETE FROM jurisdiction_service_policies
                 WHERE created_by IN (:creator_created, :reviewer_created)
                    OR approved_by IN (:creator_approved, :reviewer_approved)'
            );
            $deleteActorPolicies->execute([
                'creator_created' => $creator, 'reviewer_created' => $reviewer,
                'creator_approved' => $creator, 'reviewer_approved' => $reviewer,
            ]);
            $pdo->exec("DELETE FROM reference_countries WHERE country_code='NG'");
            $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = :id');
            $deleteUser->execute(['id' => $reviewer]);
            $deleteUser->execute(['id' => $creator]);
        }
    },
];
