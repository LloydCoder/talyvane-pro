<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionIdentity;
use Talyvane\Identity\Session\SessionService;

final class ReferenceDataImportService
{
    private const DATASETS = ['COUNTRY', 'SUBDIVISION', 'CURRENCY', 'LOCALE', 'LOCALE_LABEL', 'TIMEZONE', 'PHONE'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function adminList(string $sessionToken, ?int $now = null): array
    {
        $now ??= time();
        $this->requireActor($sessionToken, 'reference.data.manage', $now);
        $query = $this->pdo->query(
            'SELECT id,dataset_key,dataset_mode,schema_version,source_url,source_publisher,upstream_release,retrieved_at,
                    source_sha256,normalized_records_sha256,license_id,license_url,attribution_text,importer_version,source_revision,status,records_read,records_accepted,records_rejected,created_by,
                    reviewed_by,reviewed_at,promoted_at,created_at
             FROM reference_dataset_imports ORDER BY created_at DESC,id DESC LIMIT 100'
        );
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The source artifact is hashed but never retained. Only normalized records and provenance metadata are stored.
     *
     * @param array<string, string> $manifest
     * @param list<array<string, string|int|null>> $records
     */
    public function stage(
        string $sessionToken,
        array $manifest,
        string $sourceArtifact,
        array $records,
        ?int $now = null,
    ): string {
        $now ??= time();
        $actor = $this->requireActor($sessionToken, 'reference.data.manage', $now);
        $dataset = strtoupper(trim($manifest['dataset_key'] ?? ''));
        if (!in_array($dataset, self::DATASETS, true) || $records === [] || count($records) > 20000
            || !in_array(strtoupper(trim($manifest['dataset_mode'] ?? '')), ['SNAPSHOT', 'DELTA'], true)) {
            throw new DomainException('Reference dataset type, mode or record count is invalid.');
        }
        $required = [
            'dataset_mode', 'schema_version', 'source_url', 'source_publisher', 'upstream_release',
            'retrieved_at', 'source_sha256', 'normalized_records_sha256', 'license_id', 'license_url',
            'attribution_text', 'importer_version', 'source_revision',
        ];
        foreach ($required as $field) {
            if (!is_string($manifest[$field] ?? null) || trim($manifest[$field]) === '') {
                throw new DomainException('Reference dataset manifest is incomplete: ' . $field);
            }
        }
        $sourceParts = parse_url($manifest['source_url']);
        $licenseParts = parse_url($manifest['license_url']);
        if (strlen($sourceArtifact) < 1 || strlen($sourceArtifact) > 25 * 1024 * 1024
            || !is_array($sourceParts) || !isset($sourceParts['host']) || isset($sourceParts['user']) || isset($sourceParts['pass'])
            || !is_array($licenseParts) || !isset($licenseParts['host']) || isset($licenseParts['user']) || isset($licenseParts['pass'])
            || strlen($manifest['source_url']) > 500
            || filter_var($manifest['source_url'], FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($manifest['source_url'], PHP_URL_SCHEME)) !== 'https'
            || strlen($manifest['source_publisher']) > 160
            || strlen($manifest['upstream_release']) > 80
            || strlen($manifest['schema_version']) > 32
            || strlen($manifest['license_id']) > 80
            || strlen($manifest['license_url']) > 500
            || filter_var($manifest['license_url'], FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($manifest['license_url'], PHP_URL_SCHEME)) !== 'https'
            || strlen($manifest['attribution_text']) > 1000
            || strlen($manifest['importer_version']) > 80
            || strlen($manifest['source_revision']) > 80
            || preg_match('/\A[a-f0-9]{64}\z/D', strtolower($manifest['source_sha256'])) !== 1
            || !hash_equals(strtolower($manifest['source_sha256']), hash('sha256', $sourceArtifact))) {
            throw new DomainException('Reference dataset provenance or source checksum is invalid.');
        }
        $retrievedAt = self::parseUtc($manifest['retrieved_at']);
        if ($retrievedAt->getTimestamp() > $now) {
            throw new DomainException('Reference dataset retrieval timestamp cannot be in the future.');
        }

        $normalized = [];
        $keys = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                throw new DomainException('Reference dataset records must be objects.');
            }
            $validated = $this->validateRecord($dataset, $record);
            $key = $this->recordKey($dataset, $validated);
            if (isset($keys[$key])) {
                throw new DomainException('Reference dataset contains duplicate record keys.');
            }
            $keys[$key] = true;
            $normalized[] = [$key, $validated];
        }

        $normalizedPayload = array_map(static fn (array $item): array => $item[1], $normalized);
        $normalizedChecksum = hash('sha256', json_encode($normalizedPayload, JSON_THROW_ON_ERROR));
        if (preg_match('/\\A[a-f0-9]{64}\\z/D', strtolower($manifest['normalized_records_sha256'])) !== 1
            || !hash_equals(strtolower($manifest['normalized_records_sha256']), $normalizedChecksum)) {
            throw new DomainException('Normalized reference records checksum does not match the validated payload.');
        }

        return $this->withinTransaction(function () use ($manifest, $dataset, $normalized, $normalizedChecksum, $actor, $now): string {
            $id = self::uuid();
            $date = gmdate('Y-m-d H:i:s', $now);
            $insert = $this->pdo->prepare(
                "INSERT INTO reference_dataset_imports
                 (id,dataset_key,dataset_mode,schema_version,source_url,source_publisher,upstream_release,retrieved_at,
                  source_sha256,normalized_records_sha256,license_id,license_url,attribution_text,importer_version,source_revision,
                  status,records_read,records_accepted,records_rejected,created_by,created_at)
                 VALUES (:id,:dataset,:mode,:schema,:source,:publisher,:release,:retrieved,:checksum,:normalized_checksum,:license,
                         :license_url,:attribution,:importer,:revision,'STAGED',:read_count,:accepted,0,:actor,:created)"
            );
            $insert->execute([
                'id' => $id, 'dataset' => $dataset, 'mode' => strtoupper(trim($manifest['dataset_mode'])), 'schema' => $manifest['schema_version'],
                'source' => $manifest['source_url'], 'publisher' => $manifest['source_publisher'],
                'release' => $manifest['upstream_release'], 'retrieved' => $manifest['retrieved_at'],
                'checksum' => strtolower($manifest['source_sha256']), 'normalized_checksum' => $normalizedChecksum, 'license' => $manifest['license_id'],
                'license_url' => $manifest['license_url'], 'attribution' => $manifest['attribution_text'],
                'importer' => $manifest['importer_version'], 'revision' => $manifest['source_revision'],
                'read_count' => count($normalized), 'accepted' => count($normalized),
                'actor' => $actor->userId, 'created' => $date,
            ]);
            $recordInsert = $this->pdo->prepare(
                'INSERT INTO reference_dataset_records (import_id,record_key,payload_json,created_at)
                 VALUES (:import,:record_key,:payload,:created)'
            );
            foreach ($normalized as [$key, $record]) {
                $recordInsert->execute([
                    'import' => $id, 'record_key' => $key,
                    'payload' => json_encode($record, JSON_THROW_ON_ERROR),
                    'created' => $date,
                ]);
            }
            $this->appendEvent($id, 'IMPORT_STAGED', $actor->userId, 'Validated and staged ' . count($normalized) . ' reference records.', $date);
            return $id;
        });
    }

    public function approve(string $sessionToken, string $importId, string $reason, ?int $now = null): void
    {
        $now ??= time();
        self::assertReason($reason);
        $this->withinTransaction(function () use ($sessionToken, $importId, $reason, $now): void {
            $actor = $this->requireActor($sessionToken, 'reference.data.approve', $now);
            $query = $this->pdo->prepare('SELECT * FROM reference_dataset_imports WHERE id=:id LIMIT 1 FOR UPDATE');
            $query->execute(['id' => $importId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['status'] !== 'STAGED'
                || hash_equals((string) $row['created_by'], $actor->userId)) {
                throw new DomainException('Reference data approval requires an independent reviewer and a staged import.');
            }
            $date = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE reference_dataset_imports SET status='APPROVED',reviewed_by=:reviewer,
                 reviewed_at=:reviewed WHERE id=:id AND status='STAGED'"
            );
            $update->execute(['reviewer' => $actor->userId, 'reviewed' => $date, 'id' => $importId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Reference import approval lost a concurrent state transition.');
            }
            $this->appendEvent($importId, 'IMPORT_APPROVED', $actor->userId, trim($reason), $date);
        });
    }

    public function promote(string $sessionToken, string $importId, string $reason, ?int $now = null): void
    {
        $now ??= time();
        self::assertReason($reason);
        $this->withinTransaction(function () use ($sessionToken, $importId, $reason, $now): void {
            $actor = $this->requireActor($sessionToken, 'reference.data.promote', $now);
            $query = $this->pdo->prepare('SELECT * FROM reference_dataset_imports WHERE id=:id LIMIT 1 FOR UPDATE');
            $query->execute(['id' => $importId]);
            $import = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($import) || $import['status'] !== 'APPROVED'
                || hash_equals((string) $import['created_by'], $actor->userId)
                || hash_equals((string) $import['reviewed_by'], $actor->userId)) {
                throw new DomainException('Promotion requires a third authorized operator after independent approval.');
            }
            $records = $this->pdo->prepare(
                'SELECT record_key,payload_json FROM reference_dataset_records WHERE import_id=:id ORDER BY record_key'
            );
            $records->execute(['id' => $importId]);
            $rows = $records->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === [] || count($rows) !== (int) $import['records_accepted']) {
                throw new DomainException('Reference import staging records are incomplete.');
            }
            $date = gmdate('Y-m-d H:i:s', $now);
            if ($import['dataset_mode'] === 'SNAPSHOT') {
                $this->deactivateDataset((string) $import['dataset_key']);
            }
            foreach ($rows as $row) {
                $record = json_decode((string) $row['payload_json'], true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($record)) {
                    throw new DomainException('A staged reference record is corrupt.');
                }
                $this->promoteRecord((string) $import['dataset_key'], $record, $import, $date);
            }
            $update = $this->pdo->prepare(
                "UPDATE reference_dataset_imports SET status='PROMOTED',promoted_at=:promoted
                 WHERE id=:id AND status='APPROVED'"
            );
            $update->execute(['promoted' => $date, 'id' => $importId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Reference import promotion lost a concurrent state transition.');
            }
            $this->appendEvent($importId, 'IMPORT_PROMOTED', $actor->userId, trim($reason), $date);
        });
    }

    /** @param array<string, string|int|null> $record @return array<string, string|int|null> */
    private function validateRecord(string $dataset, array $record): array
    {
        $allowed = match ($dataset) {
            'COUNTRY' => ['country_code', 'alpha3_code', 'numeric_code', 'default_currency', 'default_language_tag'],
            'SUBDIVISION' => ['subdivision_code', 'country_code', 'parent_code', 'subdivision_name', 'subdivision_type'],
            'CURRENCY' => ['currency_code', 'numeric_code', 'minor_unit', 'currency_status', 'valid_from', 'valid_until', 'withdrawn_at', 'cash_rounding_increment_minor', 'cash_rounding_mode', 'display_name', 'currency_symbol'],
            'LOCALE' => ['locale_tag', 'language_tag', 'territory_code'],
            'LOCALE_LABEL' => ['display_locale_tag', 'target_type', 'target_code', 'display_name'],
            'TIMEZONE' => ['time_zone_id'],
            'PHONE' => ['country_code', 'calling_code'],
        };
        if (array_diff(array_keys($record), $allowed) !== []) {
            throw new DomainException('Reference dataset record contains unsupported fields.');
        }
        foreach ($record as $value) {
            if ($value !== null && !is_string($value) && !is_int($value)) {
                throw new DomainException('Reference dataset values must be scalar strings or integers.');
            }
        }
        $string = static fn (string $key): string => is_string($record[$key] ?? null) ? trim((string) $record[$key]) : '';
        switch ($dataset) {
            case 'COUNTRY':
                $code = $string('country_code');
                if (!preg_match('/\A[A-Z]{2}\z/D', $code)
                    || !preg_match('/\A[A-Z]{3}\z/D', $string('alpha3_code'))
                    || !preg_match('/\A[0-9]{3}\z/D', $string('numeric_code'))
                    || ($string('default_currency') !== '' && !preg_match('/\A[A-Z]{3}\z/D', $string('default_currency')))
                    || ($string('default_language_tag') !== '' && !self::validLanguageTag($string('default_language_tag')))) {
                    throw new DomainException('Country reference record is invalid.');
                }
                break;
            case 'SUBDIVISION':
                $code = $string('subdivision_code');
                $country = $string('country_code');
                $parent = $string('parent_code');
                if (!preg_match('/\A[A-Z]{2}-[A-Z0-9]{1,3}\z/D', $code)
                    || !preg_match('/\A[A-Z]{2}\z/D', $country)
                    || !str_starts_with($code, $country . '-')
                    || ($parent !== '' && (!preg_match('/\A[A-Z]{2}-[A-Z0-9]{1,3}\z/D', $parent)
                        || !str_starts_with($parent, $country . '-')))
                    || $string('subdivision_name') === '' || strlen($string('subdivision_name')) > 160
                    || strlen($string('subdivision_type')) > 48) {
                    throw new DomainException('Subdivision reference record is invalid.');
                }
                break;
            case 'CURRENCY':
                foreach (['currency_status', 'valid_from', 'valid_until', 'withdrawn_at', 'cash_rounding_mode', 'display_name', 'currency_symbol'] as $optionalStringField) {
                    if (isset($record[$optionalStringField]) && !is_string($record[$optionalStringField])) {
                        throw new DomainException('Currency reference metadata fields must use their declared string types.');
                    }
                }
                $code = $string('currency_code');
                $minor = $record['minor_unit'] ?? null;
                $currencyStatus = $string('currency_status') !== '' ? $string('currency_status') : 'CURRENT';
                $validFrom = $string('valid_from');
                $validUntil = $string('valid_until');
                $withdrawnAt = $string('withdrawn_at');
                if ($withdrawnAt !== '') {
                    self::parseUtc($withdrawnAt);
                }
                $cashIncrement = $record['cash_rounding_increment_minor'] ?? 1;
                $cashMode = $string('cash_rounding_mode') !== '' ? $string('cash_rounding_mode') : 'HALF_UP';
                if (!preg_match('/\\A[A-Z]{3}\\z/D', $code)
                    || !preg_match('/\\A[0-9]{3}\\z/D', $string('numeric_code'))
                    || !is_int($minor) || $minor < 0 || $minor > 4
                    || !in_array($currencyStatus, ['CURRENT', 'HISTORIC', 'FUND'], true)
                    || !is_int($cashIncrement) || $cashIncrement < 1 || $cashIncrement > 1000
                    || !in_array($cashMode, ['HALF_UP', 'HALF_EVEN', 'DOWN', 'UP'], true)
                    || strlen($string('display_name')) > 120 || strlen($string('currency_symbol')) > 16
                    || ($validFrom !== '' && !self::validDate($validFrom))
                    || ($validUntil !== '' && !self::validDate($validUntil))
                    || ($validFrom !== '' && $validUntil !== '' && $validUntil <= $validFrom)) {
                    throw new DomainException('Currency reference record is invalid.');
                }
                break;
            case 'LOCALE':
                $code = $string('locale_tag');
                if (!self::validLanguageTag($code) || !self::validLanguageTag($string('language_tag'))
                    || ($string('territory_code') !== '' && !preg_match('/\A[A-Z]{2}\z/D', $string('territory_code')))) {
                    throw new DomainException('Locale reference record is invalid.');
                }
                break;
            case 'LOCALE_LABEL':
                $code = $string('display_locale_tag') . '|' . $string('target_type') . '|' . $string('target_code');
                $targetType = $string('target_type');
                $targetCode = $string('target_code');
                if (!self::validLanguageTag($string('display_locale_tag'))
                    || !in_array($targetType, ['LANGUAGE', 'TERRITORY', 'CURRENCY'], true)
                    || ($targetType === 'LANGUAGE' && !self::validLanguageTag($targetCode))
                    || ($targetType === 'TERRITORY' && !preg_match('/\A[A-Z]{2}\z/D', $targetCode))
                    || ($targetType === 'CURRENCY' && !preg_match('/\A[A-Z]{3}\z/D', $targetCode))
                    || $string('display_name') === '' || strlen($string('display_name')) > 160) {
                    throw new DomainException('Localized reference display-name record is invalid.');
                }
                break;
            case 'TIMEZONE':
                $code = $string('time_zone_id');
                if ($code !== 'UTC' && !in_array($code, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                    throw new DomainException('Time-zone identifier is not present in the runtime IANA database.');
                }
                break;
            case 'PHONE':
                $code = $string('country_code');
                if (!preg_match('/\A[A-Z]{2}\z/D', $code)
                    || !preg_match('/\A[1-9][0-9]{0,2}\z/D', $string('calling_code'))) {
                    throw new DomainException('Phone calling-code reference record is invalid.');
                }
                break;
        }
        return $record;
    }

    private function deactivateDataset(string $dataset): void
    {
        $table = match ($dataset) {
            'COUNTRY' => 'reference_countries',
            'SUBDIVISION' => 'reference_subdivisions',
            'CURRENCY' => 'reference_currencies',
            'LOCALE' => 'reference_locales',
            'LOCALE_LABEL' => 'reference_locale_display_names',
            'TIMEZONE' => 'reference_timezones',
            'PHONE' => 'reference_phone_metadata',
        };
        $this->pdo->exec('UPDATE ' . $table . ' SET active_reference=0 WHERE active_reference=1');
    }

    /** @param array<string, string|int|null> $record */
    private function recordKey(string $dataset, array $record): string
    {
        return match ($dataset) {
            'COUNTRY', 'PHONE' => (string) $record['country_code'],
            'SUBDIVISION' => (string) $record['subdivision_code'],
            'CURRENCY' => (string) $record['currency_code'],
            'LOCALE' => (string) $record['locale_tag'],
            'LOCALE_LABEL' => (string) $record['display_locale_tag'] . '|' . (string) $record['target_type'] . '|' . (string) $record['target_code'],
            'TIMEZONE' => (string) $record['time_zone_id'],
        };
    }

    /** @param array<string, string|int|null> $record @param array<string, mixed> $import */
    private function promoteRecord(string $dataset, array $record, array $import, string $date): void
    {
        $meta = [
            'version' => $import['upstream_release'],
            'source' => $import['source_url'],
            'checksum' => $import['source_sha256'],
            'licence' => $import['license_id'] . ' | ' . $import['license_url'] . ' | ' . $import['attribution_text'],
            'imported' => $date,
        ];
        switch ($dataset) {
            case 'COUNTRY':
                $this->pdo->prepare(
                    'INSERT INTO reference_countries
                     (country_code,alpha3_code,numeric_code,default_currency,default_language_tag,active_reference,
                      dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                     VALUES (:code,:alpha3,:numeric,:currency,:language,1,:version,:source,:checksum,:licence,:imported)
                     ON DUPLICATE KEY UPDATE alpha3_code=VALUES(alpha3_code),numeric_code=VALUES(numeric_code),
                      default_currency=VALUES(default_currency),default_language_tag=VALUES(default_language_tag),
                      active_reference=1,dataset_version=VALUES(dataset_version),source_reference=VALUES(source_reference),
                      source_checksum=VALUES(source_checksum),licence_notice=VALUES(licence_notice),imported_at=VALUES(imported_at)'
                )->execute([
                    'code' => $record['country_code'], 'alpha3' => $record['alpha3_code'], 'numeric' => $record['numeric_code'],
                    'currency' => $record['default_currency'] ?? null, 'language' => $record['default_language_tag'] ?? null,
                    ...$meta,
                ]);
                break;
            case 'SUBDIVISION':
                $exists = $this->pdo->prepare('SELECT 1 FROM reference_countries WHERE country_code=:country AND active_reference=1');
                $exists->execute(['country' => $record['country_code']]);
                if ($exists->fetchColumn() === false) {
                    throw new DomainException('Subdivision cannot be promoted before its country reference.');
                }
                $this->pdo->prepare(
                    'INSERT INTO reference_subdivisions
                     (subdivision_code,country_code,parent_code,subdivision_name,subdivision_type,active_reference,
                      dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                     VALUES (:code,:country,NULL,:name,:type,1,:version,:source,:checksum,:licence,:imported)
                     ON DUPLICATE KEY UPDATE country_code=VALUES(country_code),subdivision_name=VALUES(subdivision_name),
                      subdivision_type=VALUES(subdivision_type),active_reference=1,dataset_version=VALUES(dataset_version),
                      source_reference=VALUES(source_reference),source_checksum=VALUES(source_checksum),
                      licence_notice=VALUES(licence_notice),imported_at=VALUES(imported_at)'
                )->execute([
                    'code' => $record['subdivision_code'], 'country' => $record['country_code'],
                    'name' => $record['subdivision_name'], 'type' => $record['subdivision_type'] ?? null,
                    ...$meta,
                ]);
                if (is_string($record['parent_code'] ?? null) && $record['parent_code'] !== '') {
                    $this->pdo->prepare('UPDATE reference_subdivisions SET parent_code=:parent WHERE subdivision_code=:code')
                        ->execute(['parent' => $record['parent_code'], 'code' => $record['subdivision_code']]);
                }
                break;
            case 'CURRENCY':
                $currencyStatus = (string) ($record['currency_status'] ?? 'CURRENT');
                $validFrom = is_string($record['valid_from'] ?? null) ? $record['valid_from'] : '';
                $validUntil = is_string($record['valid_until'] ?? null) ? $record['valid_until'] : '';
                $withdrawnAt = is_string($record['withdrawn_at'] ?? null) ? $record['withdrawn_at'] : '';
                $asOfDate = substr($date, 0, 10);
                $active = $currencyStatus === 'CURRENT' && $withdrawnAt === ''
                    && ($validFrom === '' || $validFrom <= $asOfDate)
                    && ($validUntil === '' || $validUntil > $asOfDate) ? 1 : 0;
                $this->pdo->prepare(
                    'INSERT INTO reference_currencies
                     (currency_code,numeric_code,minor_unit,currency_status,valid_from,valid_until,withdrawn_at,display_name,currency_symbol,
                      cash_rounding_increment_minor,cash_rounding_mode,active_reference,dataset_version,source_reference,
                      source_checksum,licence_notice,imported_at)
                     VALUES (:code,:numeric,:minor,:status,:valid_from,:valid_until,:withdrawn_at,:display_name,:symbol,
                      :cash_increment,:cash_mode,:active,:version,:source,:checksum,:licence,:imported)
                     ON DUPLICATE KEY UPDATE numeric_code=VALUES(numeric_code),minor_unit=VALUES(minor_unit),
                      currency_status=VALUES(currency_status),valid_from=VALUES(valid_from),valid_until=VALUES(valid_until),
                      withdrawn_at=VALUES(withdrawn_at),display_name=VALUES(display_name),currency_symbol=VALUES(currency_symbol),
                      cash_rounding_increment_minor=VALUES(cash_rounding_increment_minor),
                      cash_rounding_mode=VALUES(cash_rounding_mode),active_reference=VALUES(active_reference),
                      dataset_version=VALUES(dataset_version),source_reference=VALUES(source_reference),
                      source_checksum=VALUES(source_checksum),licence_notice=VALUES(licence_notice),imported_at=VALUES(imported_at)'
                )->execute([
                    'code' => $record['currency_code'], 'numeric' => $record['numeric_code'],
                    'minor' => $record['minor_unit'], 'status' => $currencyStatus,
                    'valid_from' => $validFrom !== '' ? $validFrom : null,
                    'valid_until' => $validUntil !== '' ? $validUntil : null,
                    'withdrawn_at' => $withdrawnAt !== '' ? $withdrawnAt : null,
                    'display_name' => $record['display_name'] ?? null,
                    'symbol' => $record['currency_symbol'] ?? null,
                    'cash_increment' => $record['cash_rounding_increment_minor'] ?? 1,
                    'cash_mode' => $record['cash_rounding_mode'] ?? 'HALF_UP',
                    'active' => $active, ...$meta,
                ]);
                break;
            case 'LOCALE':
                $this->pdo->prepare(
                    'INSERT INTO reference_locales
                     (locale_tag,language_tag,territory_code,active_reference,dataset_version,source_reference,
                      source_checksum,licence_notice,imported_at)
                     VALUES (:locale,:language,:territory,1,:version,:source,:checksum,:licence,:imported)
                     ON DUPLICATE KEY UPDATE language_tag=VALUES(language_tag),territory_code=VALUES(territory_code),
                      active_reference=1,dataset_version=VALUES(dataset_version),source_reference=VALUES(source_reference),
                      source_checksum=VALUES(source_checksum),licence_notice=VALUES(licence_notice),imported_at=VALUES(imported_at)'
                )->execute([
                    'locale' => $record['locale_tag'], 'language' => $record['language_tag'],
                    'territory' => $record['territory_code'] ?? null, ...$meta,
                ]);
                break;
            case 'LOCALE_LABEL':
                $this->pdo->prepare(
                    'INSERT INTO reference_locale_display_names
                     (display_locale_tag,target_type,target_code,display_name,active_reference,dataset_version,
                      source_reference,source_checksum,licence_notice,imported_at)
                     VALUES (:locale,:type,:code,:name,1,:version,:source,:checksum,:licence,:imported)
                     ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),active_reference=1,
                      dataset_version=VALUES(dataset_version),source_reference=VALUES(source_reference),
                      source_checksum=VALUES(source_checksum),licence_notice=VALUES(licence_notice),
                      imported_at=VALUES(imported_at)'
                )->execute([
                    'locale' => $record['display_locale_tag'], 'type' => $record['target_type'],
                    'code' => $record['target_code'], 'name' => $record['display_name'], ...$meta,
                ]);
                break;
            case 'TIMEZONE':
                $this->pdo->prepare(
                    'INSERT INTO reference_timezones
                     (time_zone_id,tzdb_release,active_reference,source_reference,source_checksum,licence_notice,imported_at)
                     VALUES (:zone,:version,1,:source,:checksum,:licence,:imported)
                     ON DUPLICATE KEY UPDATE tzdb_release=VALUES(tzdb_release),active_reference=1,
                      source_reference=VALUES(source_reference),source_checksum=VALUES(source_checksum),
                      licence_notice=VALUES(licence_notice),imported_at=VALUES(imported_at)'
                )->execute(['zone' => $record['time_zone_id'], ...$meta]);
                break;
            case 'PHONE':
                $exists = $this->pdo->prepare('SELECT 1 FROM reference_countries WHERE country_code=:country AND active_reference=1');
                $exists->execute(['country' => $record['country_code']]);
                if ($exists->fetchColumn() === false) {
                    throw new DomainException('Phone metadata cannot be promoted before its country reference.');
                }
                $this->pdo->prepare(
                    'INSERT INTO reference_phone_metadata
                     (country_code,calling_code,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                     VALUES (:country,:calling,1,:version,:source,:checksum,:licence,:imported)
                     ON DUPLICATE KEY UPDATE calling_code=VALUES(calling_code),active_reference=1,dataset_version=VALUES(dataset_version),
                      source_reference=VALUES(source_reference),source_checksum=VALUES(source_checksum),
                      licence_notice=VALUES(licence_notice),imported_at=VALUES(imported_at)'
                )->execute(['country' => $record['country_code'], 'calling' => $record['calling_code'], ...$meta]);
                break;
        }
    }

    private function requireActor(string $sessionToken, string $permission, int $now): SessionIdentity
    {
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || $actor->authLevel < 2 || $actor->createdAt < $now - 300
            || !$this->authorization->allows($actor->userId, $permission, [], $actor->authLevel)) {
            throw new DomainException('A recent MFA-authenticated administrator with the required permission is required.');
        }
        return $actor;
    }

    private function appendEvent(string $importId, string $event, string $actorId, string $reason, string $date): void
    {
        $query = $this->pdo->prepare(
            'SELECT COALESCE(MAX(event_sequence),0)+1 FROM reference_dataset_events WHERE import_id=:import'
        );
        $query->execute(['import' => $importId]);
        $this->pdo->prepare(
            'INSERT INTO reference_dataset_events
             (import_id,event_sequence,event_code,actor_user_id,reason,created_at)
             VALUES (:import,:sequence,:event,:actor,:reason,:created)'
        )->execute([
            'import' => $importId, 'sequence' => (int) $query->fetchColumn(),
            'event' => $event, 'actor' => $actorId, 'reason' => $reason, 'created' => $date,
        ]);
    }

    private function withinTransaction(callable $operation): mixed
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($owns) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function validLanguageTag(string $value): bool
    {
        return preg_match('/\A[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*\z/D', $value) === 1;
    }

    private static function validDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date instanceof DateTimeImmutable
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d') === $value;
    }

    private static function parseUtc(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date instanceof DateTimeImmutable || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d H:i:s') !== $value) {
            throw new DomainException('Reference dataset timestamps must use UTC YYYY-MM-DD HH:MM:SS.');
        }
        return $date;
    }

    private static function assertReason(string $reason): void
    {
        if (trim($reason) === '' || strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new DomainException('A bounded, non-empty reference data audit reason is required.');
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
