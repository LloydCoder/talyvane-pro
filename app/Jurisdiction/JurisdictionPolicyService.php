<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class JurisdictionPolicyService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Exact-scope lookup only. Reference data is not authorization.
     * Ambiguous, missing, incomplete, expired, suspended or unreviewed records deny.
     *
     * @return array{allowed: bool, reason: string, policy_id: ?string, policy_version: ?int}
     */
    public function evaluate(string $jurisdictionCode, string $serviceCode, ?DateTimeImmutable $at = null): array
    {
        $jurisdictionCode = strtoupper(trim($jurisdictionCode));
        $serviceCode = strtoupper(trim($serviceCode));
        if (!self::validJurisdictionCode($jurisdictionCode) || !self::validServiceCode($serviceCode)) {
            return self::deny('INVALID_SCOPE');
        }
        if (!self::isKnownActiveJurisdiction($this->pdo, $jurisdictionCode)) {
            return self::deny('UNKNOWN_OR_INACTIVE_JURISDICTION');
        }

        $at ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $instant = $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $query = $this->pdo->prepare(
            "SELECT id, jurisdiction_level, policy_version, status, effective_from, effective_until,
                    legal_evidence_reference, evidence_expires_at, approved_by, created_by
             FROM jurisdiction_service_policies
             WHERE jurisdiction_code = :jurisdiction AND service_code = :service
             ORDER BY policy_version DESC"
        );
        $query->execute(['jurisdiction' => $jurisdictionCode, 'service' => $serviceCode]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($rows) || $rows === []) {
            return self::deny('NO_EXACT_POLICY');
        }

        $eligible = [];
        foreach ($rows as $row) {
            $expectedLevel = str_contains($jurisdictionCode, '-') ? 'SUBDIVISION' : 'COUNTRY';
            if ($row['jurisdiction_level'] !== $expectedLevel
                || $row['status'] !== 'APPROVED'
                || !is_string($row['legal_evidence_reference'])
                || trim($row['legal_evidence_reference']) === ''
                || !is_string($row['approved_by'])
                || hash_equals((string) $row['created_by'], (string) $row['approved_by'])
                || !is_string($row['effective_from'])
                || $row['effective_from'] > $instant
                || ($row['effective_until'] !== null && $row['effective_until'] <= $instant)
                || !is_string($row['evidence_expires_at'])
                || $row['evidence_expires_at'] <= $instant) {
                continue;
            }
            $eligible[] = $row;
        }

        if (count($eligible) !== 1) {
            return self::deny(count($eligible) > 1 ? 'AMBIGUOUS_APPROVALS' : 'NO_CURRENT_APPROVAL');
        }

        $row = $eligible[0];
        return [
            'allowed' => true,
            'reason' => 'EXACT_SCOPE_APPROVED',
            'policy_id' => (string) $row['id'],
            'policy_version' => (int) $row['policy_version'],
        ];
    }

    public static function isKnownActiveJurisdiction(PDO $pdo, string $code): bool
    {
        try {
            if (str_contains($code, '-')) {
                $query = $pdo->prepare(
                    'SELECT 1 FROM reference_subdivisions s
                     INNER JOIN reference_countries c ON c.country_code=s.country_code
                     WHERE s.subdivision_code=:code AND s.active_reference=1 AND c.active_reference=1 LIMIT 1'
                );
            } else {
                $query = $pdo->prepare(
                    'SELECT 1 FROM reference_countries WHERE country_code=:code AND active_reference=1 LIMIT 1'
                );
            }
            $query->execute(['code' => $code]);
            return $query->fetchColumn() !== false;
        } catch (\PDOException) {
            return false;
        }
    }

    public static function validJurisdictionCode(string $code): bool
    {
        return preg_match('/\A(?:[A-Z]{2}|[A-Z]{2}-[A-Z0-9]{1,3})\z/D', $code) === 1;
    }

    public static function validServiceCode(string $code): bool
    {
        return in_array($code, [
            'COMPANIONSHIP',
            'PROFILE_PUBLICATION',
            'MEDIA_PUBLICATION',
            'BOOKING',
            'PAYMENTS',
            'MEMBERSHIPS',
            'ADVERTISING',
            'COMMUNICATIONS',
            'AGE_ASSURANCE',
            'DATA_RETENTION',
        ], true);
    }

    /** @return array{allowed: false, reason: string, policy_id: null, policy_version: null} */
    private static function deny(string $reason): array
    {
        return ['allowed' => false, 'reason' => $reason, 'policy_id' => null, 'policy_version' => null];
    }
}
