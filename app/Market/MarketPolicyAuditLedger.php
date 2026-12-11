<?php

declare(strict_types=1);

namespace Talyvane\Market;

use DomainException;
use PDO;
use Throwable;

final class MarketPolicyAuditLedger
{
    private readonly ?string $key;

    public function __construct(private readonly PDO $pdo, ?string $hmacKey = null)
    {
        if ($hmacKey === null) {
            $encoded = getenv('MARKET_POLICY_AUDIT_HMAC_KEY');
            $decoded = is_string($encoded) && $encoded !== '' ? base64_decode($encoded, true) : false;
            $hmacKey = is_string($decoded) && strlen($decoded) === 32 ? $decoded : null;
        }
        $this->key = is_string($hmacKey) && strlen($hmacKey) === 32 ? $hmacKey : null;
    }

    public function isConfigured(): bool
    {
        return $this->key !== null;
    }

    /** @param array<string, mixed> $snapshot
     *  @return array{snapshot_hash:string,snapshot_hmac:string}
     */
    public function signPolicySnapshot(array $snapshot): array
    {
        $this->requireKey();
        $hash = hash('sha256', self::canonicalJson($snapshot));
        return ['snapshot_hash' => $hash, 'snapshot_hmac' => hash_hmac('sha256', $hash, $this->key)];
    }

    /** @param array<string, mixed> $row */
    public function verifyPolicySnapshot(array $row): bool
    {
        if (!$this->isConfigured()
            || !is_string($row['snapshot_hash'] ?? null)
            || !is_string($row['snapshot_hmac'] ?? null)) {
            return false;
        }
        try {
            $payload = json_decode((string) ($row['policy_payload_json'] ?? ''), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                return false;
            }
            $snapshot = [
                'id' => (string) $row['id'],
                'jurisdiction_id' => (string) $row['jurisdiction_id'],
                'service_code' => (string) $row['service_code'],
                'version_number' => (int) $row['version_number'],
                'schema_version' => (int) $row['schema_version'],
                'enabled' => (int) $row['enabled'],
                'policy_payload' => $payload,
                'legal_evidence_reference' => $row['legal_evidence_reference'] === null ? null : (string) $row['legal_evidence_reference'],
                'legal_reviewed_by' => $row['legal_reviewed_by'] === null ? null : (string) $row['legal_reviewed_by'],
                'legal_reviewed_at' => $row['legal_reviewed_at'] === null ? null : (string) $row['legal_reviewed_at'],
                'legal_evidence_expires_at' => $row['legal_evidence_expires_at'] === null ? null : (string) $row['legal_evidence_expires_at'],
                'effective_from' => (string) $row['effective_from'],
                'effective_until' => $row['effective_until'] === null ? null : (string) $row['effective_until'],
                'created_by' => (string) $row['created_by'],
                'created_at' => (string) $row['created_at'],
            ];
            $hash = hash('sha256', self::canonicalJson($snapshot));
            return hash_equals($row['snapshot_hash'], $hash)
                && hash_equals($row['snapshot_hmac'], hash_hmac('sha256', $hash, $this->key));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Must be called inside the same transaction as the policy state transition.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function append(
        string $jurisdictionId,
        string $serviceCode,
        string $policyVersionId,
        string $eventCode,
        ?string $fromState,
        string $toState,
        string $actorUserId,
        string $reason,
        int $now,
        ?array $metadata = null
    ): void {
        $this->requireKey();
        if (!$this->pdo->inTransaction()) {
            throw new DomainException('Market policy audit events must be appended inside the policy transaction.');
        }

        $occurredAt = gmdate('Y-m-d H:i:s', $now);
        $this->pdo->prepare(
            'INSERT IGNORE INTO market_service_policy_event_heads
             (jurisdiction_id, service_code, last_sequence, last_event_hash, updated_at)
             VALUES (:jurisdiction, :service, 0, NULL, :updated)'
        )->execute([
            'jurisdiction' => $jurisdictionId,
            'service' => $serviceCode,
            'updated' => $occurredAt,
        ]);
        $headQuery = $this->pdo->prepare(
            'SELECT last_sequence, last_event_hash FROM market_service_policy_event_heads
             WHERE jurisdiction_id = :jurisdiction AND service_code = :service FOR UPDATE'
        );
        $headQuery->execute(['jurisdiction' => $jurisdictionId, 'service' => $serviceCode]);
        $head = $headQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($head) || !$this->verifyScope($jurisdictionId, $serviceCode)) {
            throw new DomainException('The market policy audit chain is invalid; policy changes are blocked.');
        }

        $sequence = (int) $head['last_sequence'] + 1;
        $previousHash = is_string($head['last_event_hash']) ? $head['last_event_hash'] : null;
        $id = self::uuid();
        $metadataJson = $metadata === null
            ? null
            : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $event = self::eventData(
            $id,
            $jurisdictionId,
            $serviceCode,
            $policyVersionId,
            $eventCode,
            $sequence,
            $fromState,
            $toState,
            $actorUserId,
            $reason,
            $metadata,
            $occurredAt,
            $previousHash
        );
        $eventHash = hash('sha256', self::canonicalJson($event));
        $eventHmac = hash_hmac('sha256', $eventHash, $this->key);

        $this->pdo->prepare(
            'INSERT INTO market_service_policy_events
             (id, jurisdiction_id, service_code, policy_version_id, event_code, sequence_number,
              from_state, to_state, actor_user_id, reason, metadata_json, previous_event_hash,
              event_hash, event_hmac, occurred_at)
             VALUES (:id, :jurisdiction, :service, :version, :event, :sequence,
              :from_state, :to_state, :actor, :reason, :metadata, :previous_hash,
              :event_hash, :event_hmac, :occurred)'
        )->execute([
            'id' => $id,
            'jurisdiction' => $jurisdictionId,
            'service' => $serviceCode,
            'version' => $policyVersionId,
            'event' => $eventCode,
            'sequence' => $sequence,
            'from_state' => $fromState,
            'to_state' => $toState,
            'actor' => $actorUserId,
            'reason' => $reason,
            'metadata' => $metadataJson,
            'previous_hash' => $previousHash,
            'event_hash' => $eventHash,
            'event_hmac' => $eventHmac,
            'occurred' => $occurredAt,
        ]);
        $this->pdo->prepare(
            'UPDATE market_service_policy_event_heads
             SET last_sequence = :sequence, last_event_hash = :hash, updated_at = :updated
             WHERE jurisdiction_id = :jurisdiction AND service_code = :service'
        )->execute([
            'sequence' => $sequence,
            'hash' => $eventHash,
            'updated' => $occurredAt,
            'jurisdiction' => $jurisdictionId,
            'service' => $serviceCode,
        ]);
    }

    public function verifyScope(string $jurisdictionId, string $serviceCode): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $headQuery = $this->pdo->prepare(
            'SELECT last_sequence, last_event_hash FROM market_service_policy_event_heads
             WHERE jurisdiction_id = :jurisdiction AND service_code = :service LIMIT 1'
        );
        $headQuery->execute(['jurisdiction' => $jurisdictionId, 'service' => $serviceCode]);
        $head = $headQuery->fetch(PDO::FETCH_ASSOC);

        $query = $this->pdo->prepare(
            'SELECT id, jurisdiction_id, service_code, policy_version_id, event_code, sequence_number,
                    from_state, to_state, actor_user_id, reason, metadata_json, previous_event_hash,
                    event_hash, event_hmac, occurred_at
             FROM market_service_policy_events
             WHERE jurisdiction_id = :jurisdiction AND service_code = :service
             ORDER BY sequence_number ASC'
        );
        $query->execute(['jurisdiction' => $jurisdictionId, 'service' => $serviceCode]);

        $expectedSequence = 1;
        $previousHash = null;
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int) $row['sequence_number'] !== $expectedSequence
                || ($row['previous_event_hash'] === null ? null : (string) $row['previous_event_hash']) !== $previousHash) {
                return false;
            }
            try {
                $metadata = $row['metadata_json'] === null
                    ? null
                    : json_decode((string) $row['metadata_json'], true, 32, JSON_THROW_ON_ERROR);
                if ($metadata !== null && !is_array($metadata)) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
            $event = self::eventData(
                (string) $row['id'],
                (string) $row['jurisdiction_id'],
                (string) $row['service_code'],
                (string) $row['policy_version_id'],
                (string) $row['event_code'],
                (int) $row['sequence_number'],
                $row['from_state'] === null ? null : (string) $row['from_state'],
                (string) $row['to_state'],
                (string) $row['actor_user_id'],
                $row['reason'] === null ? '' : (string) $row['reason'],
                $metadata,
                (string) $row['occurred_at'],
                $previousHash
            );
            $hash = hash('sha256', self::canonicalJson($event));
            if (!hash_equals((string) $row['event_hash'], $hash)
                || !hash_equals((string) $row['event_hmac'], hash_hmac('sha256', $hash, $this->key))) {
                return false;
            }
            $previousHash = $hash;
            $expectedSequence++;
        }

        $lastSequence = $expectedSequence - 1;
        if (!is_array($head)) {
            return $lastSequence === 0;
        }
        if ((int) $head['last_sequence'] !== $lastSequence) {
            return false;
        }
        $headHash = $head['last_event_hash'] === null ? null : (string) $head['last_event_hash'];
        return $headHash === $previousHash;
    }

    /** @param array<string, mixed> $data */
    private static function canonicalJson(array $data): string
    {
        $canonical = self::canonicalize($data);
        return json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $key => $child) {
            $value[$key] = self::canonicalize($child);
        }
        return $value;
    }

    /** @return array<string, mixed> */
    private static function eventData(
        string $id,
        string $jurisdictionId,
        string $serviceCode,
        string $policyVersionId,
        string $eventCode,
        int $sequence,
        ?string $fromState,
        string $toState,
        string $actorUserId,
        string $reason,
        ?array $metadata,
        string $occurredAt,
        ?string $previousHash
    ): array {
        return [
            'id' => $id,
            'jurisdiction_id' => $jurisdictionId,
            'service_code' => $serviceCode,
            'policy_version_id' => $policyVersionId,
            'event_code' => $eventCode,
            'sequence_number' => $sequence,
            'from_state' => $fromState,
            'to_state' => $toState,
            'actor_user_id' => $actorUserId,
            'reason' => $reason,
            'metadata_json' => $metadata,
            'occurred_at' => $occurredAt,
            'previous_event_hash' => $previousHash,
        ];
    }

    private function requireKey(): void
    {
        if (!$this->isConfigured()) {
            throw new DomainException('MARKET_POLICY_AUDIT_HMAC_KEY must be configured as base64-encoded 32-byte secret material.');
        }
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
