<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Globalization\ReferenceDataImporter;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Market\MarketPolicyAdminService;
use Talyvane\Market\MarketPolicyAuditLedger;
use Talyvane\Market\MarketPolicyService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'market policies fail closed and require independent approval with immutable audit' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();
        (new ReferenceDataImporter($pdo))->sync(time());

        $uuid = static function (): string {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
            $hex = bin2hex($bytes);
            return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
        };

        $now = time();
        $userIds = [$uuid(), $uuid()];
        $sessionTokens = [];
        $roleId = $pdo->query("SELECT id FROM roles WHERE role_slug='super_admin'")->fetchColumn();
        if (!is_string($roleId) && !is_int($roleId)) {
            throw new RuntimeException('Super administrator role is required for market policy integration tests.');
        }

        $insertUser = $pdo->prepare(
            "INSERT INTO users (id,email,email_normalized,password_hash,status,email_verified_at,created_at,updated_at)
             VALUES (:id,:email,:normalized,'test-only-hash','ACTIVE',:verified,:created,:updated)"
        );
        foreach ($userIds as $index => $userId) {
            $email = 'market-policy-' . bin2hex(random_bytes(8)) . '@example.test';
            $date = gmdate('Y-m-d H:i:s', $now);
            $insertUser->execute([
                'id' => $userId,
                'email' => $email,
                'normalized' => $email,
                'verified' => $date,
                'created' => $date,
                'updated' => $date,
            ]);
            $pdo->prepare(
                "INSERT INTO user_roles (user_id,role_id,scope_type,scope_id)
                 VALUES (:user,:role,'global',NULL)"
            )->execute(['user' => $userId, 'role' => $roleId]);

            $challengeId = $uuid();
            $challengeDate = gmdate('Y-m-d H:i:s', $now);
            $pdo->prepare(
                'INSERT INTO auth_challenges
                 (id,user_id,challenge_hash,attempts,expires_at,consumed_at,verified_at,created_at)
                 VALUES (:id,:user,:hash,0,:expires,:consumed,:verified,:created)'
            )->execute([
                'id' => $challengeId,
                'user' => $userId,
                'hash' => hash('sha256', random_bytes(32)),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => $challengeDate,
                'verified' => $challengeDate,
                'created' => $challengeDate,
            ]);
            $sessionTokens[] = (new SessionService($pdo))->createFromMfaChallenge($userId, $challengeId, $now)->sessionToken;
        }

        $ngId = $pdo->query("SELECT id FROM jurisdictions WHERE jurisdiction_code='NG' AND jurisdiction_type='COUNTRY' LIMIT 1")->fetchColumn();
        if (!is_string($ngId)) {
            throw new RuntimeException('Reference importer did not create Nigeria country jurisdiction.');
        }
        $childCode = 'NG-TEST-' . strtoupper(bin2hex(random_bytes(3)));
        $childId = $uuid();
        $date = gmdate('Y-m-d H:i:s', $now);
        $pdo->prepare(
            "INSERT INTO jurisdictions
             (id,jurisdiction_code,jurisdiction_type,country_code,parent_id,source_key,source_code,status,created_at,updated_at)
             VALUES (:id,:code,'LOCAL','NG',:parent,'TEST',:source,'ACTIVE',:created,:updated)"
        )->execute([
            'id' => $childId,
            'code' => $childCode,
            'parent' => $ngId,
            'source' => $childCode,
            'created' => $date,
            'updated' => $date,
        ]);

        $sessions = new SessionService($pdo);
        $auditKey = random_bytes(32);
        $admin = new MarketPolicyAdminService($pdo, $sessions, new AuthorizationService($pdo), $auditKey);
        $policy = new MarketPolicyService($pdo, $auditKey);
        $auditLedger = new MarketPolicyAuditLedger($pdo, $auditKey);

        if ($policy->isEnabled('NG', 'BOOKING', $now)
            || $policy->isEnabled('NG', 'PAYMENTS', $now)
            || $policy->isEnabled($childCode, 'BOOKING', $now)
            || $policy->isEnabled('ZZ', 'BOOKING', $now)
            || $policy->isEnabled('NG', 'UNKNOWN_SERVICE', $now)) {
            throw new RuntimeException('Unknown or unapproved jurisdiction/service combinations must default to DENY.');
        }

        $payload = [
            'schema_version' => 1,
            'controls' => [
                'minimum_age' => 18,
                'age_assurance_required' => true,
                'safeguarding_review_reference' => 'SAFEGUARDING-REVIEW-TEST-2026',
            ],
        ];
        $effectiveFrom = $now + 5;
        $effectiveUntil = $now + 1800;
        $evidenceExpires = $now + 1800;
        $versionId = $admin->createDraft(
            $sessionTokens[0], 'NG', 'BOOKING', true, $payload,
            $effectiveFrom, $effectiveUntil, 'LEGAL-REVIEW-TEST-2026',
            'External counsel review record', $now - 60, $evidenceExpires, $now
        );
        $admin->submitForApproval($sessionTokens[0], $versionId, $now);

        try {
            $admin->approve($sessionTokens[0], $versionId, 'Self approval must fail.', $now);
            throw new RuntimeException('The policy creator must not approve their own policy.');
        } catch (DomainException $exception) {
            if (!str_contains($exception->getMessage(), 'creator')) {
                throw $exception;
            }
        }

        $admin->approve($sessionTokens[1], $versionId, 'Independent legal and operational review confirmed.', $now);
        if (!$policy->isEnabled('NG', 'BOOKING', $now + 10)) {
            throw new RuntimeException('A valid independently approved policy must enable only its exact jurisdiction/service.');
        }
        if ($policy->isEnabled($childCode, 'BOOKING', $now + 10)) {
            throw new RuntimeException('An approved country policy must not implicitly enable a child jurisdiction.');
        }
        if ($policy->isEnabled('NG', 'PAYMENTS', $now + 10)) {
            throw new RuntimeException('A booking policy must not activate payment coordination.');
        }
        if ($policy->isEnabled('NG', 'BOOKING', $now + 1800)) {
            throw new RuntimeException('An expired effective window must fail closed.');
        }

        $admin->expireDue($now + 1800, 100);
        if ($policy->isEnabled('NG', 'BOOKING', $now + 1801)) {
            throw new RuntimeException('An expired policy state must remain denied.');
        }

        $secondVersion = $admin->createDraft(
            $sessionTokens[0], 'NG', 'BOOKING', true, $payload,
            $now + 5, $now + 3600, 'LEGAL-REVIEW-TEST-2026-B',
            'External counsel review record', $now - 60, $now + 3600, $now
        );
        $admin->submitForApproval($sessionTokens[0], $secondVersion, $now);
        $admin->approve($sessionTokens[1], $secondVersion, 'Second independent review.', $now);
        if (!$policy->isEnabled('NG', 'BOOKING', $now + 10)) {
            throw new RuntimeException('A new approved version must become current.');
        }
        $admin->suspend($sessionTokens[1], 'NG', 'BOOKING', 'Immediate safeguarding suspension test.', $now + 11);
        if ($policy->isEnabled('NG', 'BOOKING', $now + 12)) {
            throw new RuntimeException('Suspension must immediately revoke market availability.');
        }

        $missingEvidenceVersion = $admin->createDraft(
            $sessionTokens[0], 'NG', 'PROFILE_PUBLICATION', true,
            [
                'schema_version' => 1,
                'controls' => [
                    'minimum_age' => 18,
                    'age_assurance_required' => true,
                    'safeguarding_review_reference' => 'SAFEGUARDING-REVIEW-TEST-2026',
                ],
            ],
            $now + 20, $now + 3600, null, null, null, null, $now
        );
        $admin->submitForApproval($sessionTokens[0], $missingEvidenceVersion, $now);
        try {
            $admin->approve($sessionTokens[1], $missingEvidenceVersion, 'Missing evidence must fail.', $now);
            throw new RuntimeException('A policy without current legal evidence must not be approved.');
        } catch (DomainException $exception) {
            if (!str_contains($exception->getMessage(), 'legal evidence')) {
                throw $exception;
            }
        }

        if (!$auditLedger->verifyScope($ngId, 'BOOKING')) {
            throw new RuntimeException('The signed market policy audit chain must verify after normal lifecycle operations.');
        }
        $snapshotQuery = $pdo->prepare('SELECT * FROM market_service_policy_versions WHERE id = :id');
        $snapshotQuery->execute(['id' => $secondVersion]);
        $snapshot = $snapshotQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($snapshot) || !$auditLedger->verifyPolicySnapshot($snapshot)) {
            throw new RuntimeException('The immutable policy snapshot signature must verify.');
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE market_service_policy_versions SET enabled = 0 WHERE id = :id')
            ->execute(['id' => $secondVersion]);
        $snapshotQuery->execute(['id' => $secondVersion]);
        $tamperedSnapshot = $snapshotQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($tamperedSnapshot) || $auditLedger->verifyPolicySnapshot($tamperedSnapshot)) {
            $pdo->rollBack();
            throw new RuntimeException('Policy snapshot tampering must be detected by its HMAC signature.');
        }
        $pdo->rollBack();

        $eventQuery = $pdo->prepare(
            'SELECT id FROM market_service_policy_events
             WHERE jurisdiction_id = :jurisdiction AND service_code = :service
             ORDER BY sequence_number DESC LIMIT 1'
        );
        $eventQuery->execute(['jurisdiction' => $ngId, 'service' => 'BOOKING']);
        $latestEventId = $eventQuery->fetchColumn();
        if (!is_string($latestEventId)) {
            throw new RuntimeException('The policy lifecycle must append signed audit events.');
        }
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE market_service_policy_events SET reason = 'tampered' WHERE id = :id")
            ->execute(['id' => $latestEventId]);
        if ($auditLedger->verifyScope($ngId, 'BOOKING')) {
            $pdo->rollBack();
            throw new RuntimeException('Audit event tampering must break the signed hash chain.');
        }
        $pdo->rollBack();
        if (!$auditLedger->verifyScope($ngId, 'BOOKING')) {
            throw new RuntimeException('The original audit chain must verify after test rollback.');
        }
    },
];
