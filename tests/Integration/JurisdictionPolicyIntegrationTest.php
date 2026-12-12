<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'jurisdiction policy evaluator enforces exact scope independent approval and current evidence' => static function (): void {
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
        $approver = $uuid();
        $policyIds = [];
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $timestamp = $now->format('Y-m-d H:i:s');
        $future = $now->modify('+30 days')->format('Y-m-d H:i:s');
        $past = $now->modify('-1 day')->format('Y-m-d H:i:s');
        $insertUser = $pdo->prepare(
            "INSERT INTO users (id,email,email_normalized,password_hash,status,email_verified_at,created_at,updated_at)
             VALUES (:id,:email,:normalized,:password,'ACTIVE',:verified,:created,:updated)"
        );
        try {
            foreach ([[$creator, 'jurisdiction-creator'], [$approver, 'jurisdiction-approver']] as [$id, $label]) {
                $email = $label . '-' . bin2hex(random_bytes(4)) . '@example.test';
                $insertUser->execute([
                    'id' => $id, 'email' => $email, 'normalized' => strtolower($email),
                    'password' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    'verified' => $timestamp, 'created' => $timestamp, 'updated' => $timestamp,
                ]);
            }

            $insertPolicy = $pdo->prepare(
                "INSERT INTO jurisdiction_service_policies
                 (id,jurisdiction_code,jurisdiction_level,service_code,policy_version,status,effective_from,effective_until,
                  legal_evidence_reference,evidence_expires_at,created_by,approved_by,approval_reason,created_at,submitted_at,approved_at)
                 VALUES (:id,:jurisdiction,:level,:service,:version,:status,:starts,NULL,:evidence,:evidence_expiry,
                         :creator,:approver,'Integration test approval',:created,:submitted,:approved)"
            );
            $makePolicy = static function (
                string $jurisdiction,
                string $level,
                string $status,
                string $createdBy,
                string $approvedBy,
                string $evidenceExpiry,
                int $version = 1
            ) use ($insertPolicy, $uuid, $past, $timestamp): string {
                $id = $uuid();
                $insertPolicy->execute([
                    'id' => $id, 'jurisdiction' => $jurisdiction, 'level' => $level, 'service' => 'BOOKING',
                    'version' => $version, 'status' => $status, 'starts' => $past,
                    'evidence' => 'controlled://legal-review/integration-test',
                    'evidence_expiry' => $evidenceExpiry, 'creator' => $createdBy, 'approver' => $approvedBy,
                    'created' => $timestamp, 'submitted' => $timestamp, 'approved' => $timestamp,
                ]);
                return $id;
            };

            $insertCountry = $pdo->prepare(
                'INSERT INTO reference_countries
                 (country_code,alpha3_code,numeric_code,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                 VALUES (:code,:alpha3,:numeric,1,\'test-fixture\',\'https://example.test/countries\',:checksum,\'Synthetic fixture only\',:imported)'
            );
            foreach ([['NG','NGA','566'],['US','USA','840'],['NZ','NZL','554']] as [$code,$alpha3,$numeric]) {
                $insertCountry->execute([
                    'code' => $code, 'alpha3' => $alpha3, 'numeric' => $numeric,
                    'checksum' => str_repeat('a', 64), 'imported' => $timestamp,
                ]);
            }
            $insertSubdivision = $pdo->prepare(
                'INSERT INTO reference_subdivisions
                 (subdivision_code,country_code,subdivision_name,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                 VALUES (:code,:country,:name,1,\'test-fixture\',\'https://example.test/subdivisions\',:checksum,\'Synthetic fixture only\',:imported)'
            );
            foreach ([['NG-RI','NG','Rivers'],['US-CA','US','California']] as [$code,$country,$name]) {
                $insertSubdivision->execute([
                    'code' => $code, 'country' => $country, 'name' => $name,
                    'checksum' => str_repeat('b', 64), 'imported' => $timestamp,
                ]);
            }

            $service = new JurisdictionPolicyService($pdo);
            if ($service->evaluate('US', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('A missing exact-scope policy must deny.');
            }

            $policyIds[] = $makePolicy('NG', 'COUNTRY', 'APPROVED', $creator, $approver, $future);
            $allowed = $service->evaluate('NG', 'BOOKING', $now);
            if ($allowed['allowed'] !== true || $allowed['reason'] !== 'EXACT_SCOPE_APPROVED') {
                throw new RuntimeException('A current exact-scope approval with independent reviewer and evidence must allow.');
            }
            if ($service->evaluate('NG-RI', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('A country approval must never be inherited by a subdivision.');
            }

            $policyIds[] = $makePolicy('US-CA', 'SUBDIVISION', 'APPROVED', $creator, $approver, $future);
            if ($service->evaluate('US', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('A subdivision approval must never authorize its parent country.');
            }

            $policyIds[] = $makePolicy('NZ', 'SUBDIVISION', 'APPROVED', $creator, $approver, $future);
            if ($service->evaluate('NZ', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('A country code mislabeled as a subdivision must fail closed.');
            }

            $policyIds[] = $makePolicy('DE', 'COUNTRY', 'APPROVED', $creator, $creator, $future);
            if ($service->evaluate('DE', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('Self-approval must fail closed.');
            }

            $policyIds[] = $makePolicy('FR', 'COUNTRY', 'APPROVED', $creator, $approver, $past);
            if ($service->evaluate('FR', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('Expired legal evidence must fail closed.');
            }

            $policyIds[] = $makePolicy('GB', 'COUNTRY', 'SUSPENDED', $creator, $approver, $future);
            if ($service->evaluate('GB', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('Suspended policy must fail closed.');
            }

            $policyIds[] = $makePolicy('AU', 'COUNTRY', 'APPROVED', $creator, $approver, $future, 1);
            $policyIds[] = $makePolicy('AU', 'COUNTRY', 'APPROVED', $creator, $approver, $future, 2);
            if ($service->evaluate('AU', 'BOOKING', $now)['allowed'] !== false) {
                throw new RuntimeException('Multiple simultaneously eligible approvals must fail closed as ambiguous.');
            }
        } finally {
            if ($policyIds !== []) {
                $deletePolicies = $pdo->prepare('DELETE FROM jurisdiction_service_policies WHERE id = :id');
                foreach ($policyIds as $policyId) {
                    $deletePolicies->execute(['id' => $policyId]);
                }
            }
            $pdo->exec("DELETE FROM reference_subdivisions WHERE subdivision_code IN ('NG-RI','US-CA')");
            $pdo->exec("DELETE FROM reference_countries WHERE country_code IN ('NG','US','NZ')");
            $deleteUser = $pdo->prepare('DELETE FROM users WHERE id = :id');
            $deleteUser->execute(['id' => $approver]);
            $deleteUser->execute(['id' => $creator]);
        }
    },
];
