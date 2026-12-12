<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\ReferenceDataImportService;
use Talyvane\Jurisdiction\CurrencyMetadataService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'reference data imports enforce provenance three-person control snapshots and currency lifecycle' => static function (): void {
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
        $now = time();
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $ids = [$uuid(), $uuid(), $uuid()];
        $tokens = [];
        $importIds = [];
        $insertUser = $pdo->prepare(
            "INSERT INTO users (id,email,email_normalized,password_hash,status,email_verified_at,created_at,updated_at)
             VALUES (:id,:email,:normalized,'fixture-hash','ACTIVE',:verified,:created,:updated)"
        );
        try {
            foreach ($ids as $index => $id) {
                $email = 'reference-import-' . $index . '-' . bin2hex(random_bytes(4)) . '@example.test';
                $insertUser->execute([
                    'id' => $id, 'email' => $email, 'normalized' => $email,
                    'verified' => $timestamp, 'created' => $timestamp, 'updated' => $timestamp,
                ]);
                $pdo->prepare(
                    "INSERT INTO user_roles (user_id,role_id,scope_type,scope_id)
                     SELECT :user,id,'global',NULL FROM roles WHERE role_slug='super_admin'"
                )->execute(['user' => $id]);
                $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $tokens[] = $token;
                $pdo->prepare(
                    'INSERT INTO auth_sessions (id,user_id,token_hash,csrf_hash,auth_level,created_at,last_activity_at,expires_at)
                     VALUES (:id,:user,:token,:csrf,2,:created,:activity,:expires)'
                )->execute([
                    'id' => $uuid(), 'user' => $id, 'token' => hash('sha256', $token),
                    'csrf' => hash('sha256', random_bytes(32)), 'created' => $timestamp,
                    'activity' => $timestamp, 'expires' => gmdate('Y-m-d H:i:s', $now + 3600),
                ]);
            }

            $service = new ReferenceDataImportService($pdo, new SessionService($pdo), new AuthorizationService($pdo));
            $run = static function (string $dataset, array $records, string $release, string $mode = 'SNAPSHOT') use (
                $service, $tokens, $now, &$importIds
            ): string {
                $artifact = json_encode(['dataset' => $dataset, 'release' => $release, 'fixture' => true], JSON_THROW_ON_ERROR);
                $manifest = [
                    'dataset_key' => $dataset,
                    'dataset_mode' => $mode,
                    'schema_version' => '1.0',
                    'source_url' => 'https://www.iso.org/iso-3166-country-codes.html',
                    'source_publisher' => 'Synthetic integration fixture',
                    'upstream_release' => $release,
                    'retrieved_at' => gmdate('Y-m-d H:i:s', $now),
                    'source_sha256' => hash('sha256', $artifact),
                    'normalized_records_sha256' => hash('sha256', json_encode($records, JSON_THROW_ON_ERROR)),
                    'license_id' => 'TEST_FIXTURE_ONLY',
                    'license_url' => 'https://www.iso.org/iso-3166-country-codes.html',
                    'attribution_text' => 'Synthetic test records; not a production reference dataset.',
                    'importer_version' => 'test-importer/1.0',
                    'source_revision' => 'fixture:' . $release,
                ];
                $id = $service->stage($tokens[0], $manifest, $artifact, $records, $now);
                $importIds[] = $id;
                $service->approve($tokens[1], $id, 'Independent fixture review', $now + 1);
                $service->promote($tokens[2], $id, 'Promote reviewed fixture data', $now + 2);
                return $id;
            };

            $run('COUNTRY', [[
                'country_code' => 'NG', 'alpha3_code' => 'NGA', 'numeric_code' => '566',
                'default_currency' => 'NGN', 'default_language_tag' => 'en-NG',
            ]], 'country-fixture-v1');
            $pdo->prepare(
                "INSERT INTO reference_countries
                 (country_code,alpha3_code,numeric_code,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                 VALUES ('US','USA','840',1,'old-fixture','https://example.test/countries',:checksum,'Synthetic fixture only',:imported)"
            )->execute(['checksum' => str_repeat('b', 64), 'imported' => $timestamp]);
            $run('COUNTRY', [[
                'country_code' => 'NG', 'alpha3_code' => 'NGA', 'numeric_code' => '566',
                'default_currency' => 'NGN', 'default_language_tag' => 'en-NG',
            ]], 'country-fixture-v2');
            if ((int) $pdo->query("SELECT active_reference FROM reference_countries WHERE country_code='US'")->fetchColumn() !== 0) {
                throw new RuntimeException('A complete country snapshot must deactivate codes absent from the new release.');
            }
            $run('SUBDIVISION', [[
                'subdivision_code' => 'NG-RI', 'country_code' => 'NG',
                'parent_code' => null, 'subdivision_name' => 'Rivers', 'subdivision_type' => 'State',
            ]], 'subdivision-fixture-v1');
            $run('CURRENCY', [[
                'currency_code' => 'NGN', 'numeric_code' => '566', 'minor_unit' => 2,
                'display_name' => 'Naira', 'currency_symbol' => '₦',
                'cash_rounding_increment_minor' => 5, 'cash_rounding_mode' => 'HALF_UP',
            ]], 'currency-fixture-v1');
            $run('CURRENCY', [[
                'currency_code' => 'EUR', 'numeric_code' => '978', 'minor_unit' => 2,
                'currency_status' => 'HISTORIC', 'valid_from' => '1999-01-01', 'valid_until' => '2002-12-31',
            ]], 'currency-historic-fixture-v1', 'DELTA');
            $run('CURRENCY', [[
                'currency_code' => 'XXX', 'numeric_code' => '999', 'minor_unit' => 2,
                'currency_status' => 'CURRENT', 'withdrawn_at' => gmdate('Y-m-d H:i:s', $now - 60),
            ]], 'currency-withdrawn-fixture-v1', 'DELTA');
            $historic = $pdo->query("SELECT currency_status,valid_from,valid_until,active_reference FROM reference_currencies WHERE currency_code='EUR'")->fetch(PDO::FETCH_ASSOC);
            if (!is_array($historic) || $historic['currency_status'] !== 'HISTORIC'
                || $historic['valid_from'] !== '1999-01-01' || $historic['valid_until'] !== '2002-12-31'
                || (int) $historic['active_reference'] !== 0
                || (int) $pdo->query("SELECT active_reference FROM reference_currencies WHERE currency_code='NGN'")->fetchColumn() !== 1) {
                throw new RuntimeException('Historic currency records must preserve validity metadata and remain inactive without deactivating current currencies.');
            }
            $currencyMetadata = new CurrencyMetadataService($pdo);
            $ngn = $currencyMetadata->activeCurrency('NGN', new DateTimeImmutable('now', new DateTimeZone('UTC')));
            if (!is_array($ngn) || $ngn['display_name'] !== 'Naira' || $ngn['currency_symbol'] !== '₦'
                || $ngn['cash_rounding_increment_minor'] !== 5 || $ngn['cash_rounding_mode'] !== 'HALF_UP'
                || $currencyMetadata->roundCash('NGN', 103) !== 105
                || $currencyMetadata->format('NGN', 12345) !== '123.45'
                || $currencyMetadata->activeCurrency('EUR') !== null
                || $currencyMetadata->activeCurrency('XXX') !== null) {
                throw new RuntimeException('Current currency display, cash-rounding, formatting, historic and withdrawn currency behavior must be deterministic.');
            }
            $run('LOCALE', [[
                'locale_tag' => 'en-NG', 'language_tag' => 'en', 'territory_code' => 'NG',
            ]], 'locale-fixture-v1');
            $run('LOCALE_LABEL', [[
                'display_locale_tag' => 'en-NG', 'target_type' => 'CURRENCY',
                'target_code' => 'NGN', 'display_name' => 'Naira',
            ]], 'locale-label-fixture-v1');
            $run('TIMEZONE', [['time_zone_id' => 'Africa/Lagos']], 'tzdb-fixture-v1');
            $run('PHONE', [['country_code' => 'NG', 'calling_code' => '234']], 'phone-fixture-v1');

            $country = $pdo->prepare('SELECT alpha3_code,numeric_code,dataset_version FROM reference_countries WHERE country_code=:code');
            $country->execute(['code' => 'NG']);
            $countryRow = $country->fetch(PDO::FETCH_ASSOC);
            if (!is_array($countryRow) || $countryRow['alpha3_code'] !== 'NGA'
                || $countryRow['numeric_code'] !== '566' || $countryRow['dataset_version'] !== 'country-fixture-v2') {
                throw new RuntimeException('Country reference promotion must persist the versioned normalized code elements.');
            }
            $ngn = $pdo->query("SELECT minor_unit,display_name,currency_symbol,cash_rounding_increment_minor,cash_rounding_mode FROM reference_currencies WHERE currency_code='NGN'")->fetch(PDO::FETCH_ASSOC);
            $currencyMetadata = new CurrencyMetadataService($pdo);
            if ($currencyMetadata->roundCash('NGN', 123) !== 125
                || $currencyMetadata->format('NGN', 123) !== '1.23'
                || $currencyMetadata->activeCurrency('EUR') !== null || $currencyMetadata->activeCurrency('XXX') !== null
                || $pdo->query("SELECT subdivision_name FROM reference_subdivisions WHERE subdivision_code='NG-RI'")->fetchColumn() !== 'Rivers'
                || !is_array($ngn) || (int) $ngn['minor_unit'] !== 2 || $ngn['display_name'] !== 'Naira'
                || $ngn['currency_symbol'] !== '₦' || (int) $ngn['cash_rounding_increment_minor'] !== 5
                || $ngn['cash_rounding_mode'] !== 'HALF_UP'
                || $pdo->query("SELECT locale_tag FROM reference_locales WHERE locale_tag='en-NG'")->fetchColumn() !== 'en-NG'
                || $pdo->query("SELECT display_name FROM reference_locale_display_names WHERE display_locale_tag='en-NG' AND target_type='CURRENCY' AND target_code='NGN'")->fetchColumn() !== 'Naira'
                || $pdo->query("SELECT time_zone_id FROM reference_timezones WHERE time_zone_id='Africa/Lagos'")->fetchColumn() !== 'Africa/Lagos'
                || $pdo->query("SELECT calling_code FROM reference_phone_metadata WHERE country_code='NG'")->fetchColumn() !== '234') {
                throw new RuntimeException('Subdivision, currency, locale, locale display-name, time-zone and phone metadata promotion must be supported.');
            }

            $pendingArtifact = json_encode(['dataset' => 'CURRENCY', 'release' => 'pending-review'], JSON_THROW_ON_ERROR);
            $pendingRecords = [[
                'currency_code' => 'GBP', 'numeric_code' => '826', 'minor_unit' => 2,
            ]];
            $pendingManifest = [
                'dataset_key' => 'CURRENCY', 'dataset_mode' => 'DELTA', 'schema_version' => '1.0',
                'source_url' => 'https://www.iso.org/iso-4217-currency-codes.html',
                'source_publisher' => 'Synthetic integration fixture', 'upstream_release' => 'currency-pending-v1',
                'retrieved_at' => $timestamp, 'source_sha256' => hash('sha256', $pendingArtifact),
                'normalized_records_sha256' => hash('sha256', json_encode($pendingRecords, JSON_THROW_ON_ERROR)),
                'license_id' => 'TEST_FIXTURE_ONLY', 'license_url' => 'https://www.iso.org/iso-4217-currency-codes.html',
                'attribution_text' => 'Synthetic test record only.', 'importer_version' => 'test-importer/1.0',
                'source_revision' => 'fixture:pending-review',
            ];
            $pendingImport = $service->stage($tokens[0], $pendingManifest, $pendingArtifact, $pendingRecords, $now + 3);
            $importIds[] = $pendingImport;
            $creatorApprovalRejected = false;
            try {
                $service->approve($tokens[0], $pendingImport, 'Self review attempt', $now + 4);
            } catch (DomainException) {
                $creatorApprovalRejected = true;
            }
            if (!$creatorApprovalRejected) {
                throw new RuntimeException('A reference dataset creator must not approve their own import.');
            }
            $service->approve($tokens[1], $pendingImport, 'Independent review', $now + 5);
            $reviewerPromotionRejected = false;
            try {
                $service->promote($tokens[1], $pendingImport, 'Reviewer promotion attempt', $now + 6);
            } catch (DomainException) {
                $reviewerPromotionRejected = true;
            }
            if (!$reviewerPromotionRejected) {
                throw new RuntimeException('The independent reviewer must not also promote the same dataset.');
            }
            $service->promote($tokens[2], $pendingImport, 'Third-party promotion', $now + 7);

            $badArtifactRejected = false;
            try {
                $service->stage($tokens[0], [
                    'dataset_key' => 'COUNTRY', 'dataset_mode' => 'SNAPSHOT', 'schema_version' => '1.0',
                    'source_url' => 'https://example.test/source.csv', 'source_publisher' => 'Fixture',
                    'upstream_release' => 'bad-checksum', 'retrieved_at' => $timestamp,
                    'source_sha256' => str_repeat('0', 64), 'normalized_records_sha256' => hash('sha256', json_encode([['country_code' => 'US', 'alpha3_code' => 'USA', 'numeric_code' => '840']], JSON_THROW_ON_ERROR)),
                    'license_id' => 'fixture', 'license_url' => 'https://example.test/license', 'attribution_text' => 'Fixture',
                    'importer_version' => 'test/1', 'source_revision' => 'fixture',
                ], 'not-the-matching-artifact', [[
                    'country_code' => 'US', 'alpha3_code' => 'USA', 'numeric_code' => '840',
                ]], $now + 8);
            } catch (DomainException) {
                $badArtifactRejected = true;
            }
            if (!$badArtifactRejected) {
                throw new RuntimeException('A source artifact with a mismatched SHA-256 checksum must be rejected.');
            }
        } finally {
            if ($importIds !== []) {
                $deleteEvents = $pdo->prepare('DELETE FROM reference_dataset_events WHERE import_id=:id');
                $deleteRecords = $pdo->prepare('DELETE FROM reference_dataset_records WHERE import_id=:id');
                $deleteImports = $pdo->prepare('DELETE FROM reference_dataset_imports WHERE id=:id');
                foreach ($importIds as $id) {
                    $deleteEvents->execute(['id' => $id]);
                    $deleteRecords->execute(['id' => $id]);
                    $deleteImports->execute(['id' => $id]);
                }
            }
            $pdo->exec("DELETE FROM reference_phone_metadata WHERE country_code='NG'");
            $pdo->exec("DELETE FROM reference_locale_display_names WHERE display_locale_tag='en-NG'");
            $pdo->exec("DELETE FROM reference_locales WHERE locale_tag='en-NG'");
            $pdo->exec("DELETE FROM reference_timezones WHERE time_zone_id='Africa/Lagos'");
            $pdo->exec("DELETE FROM reference_currencies WHERE currency_code IN ('NGN','EUR','GBP','XXX')");
            $pdo->exec("DELETE FROM reference_subdivisions WHERE subdivision_code='NG-RI'");
            $pdo->exec("DELETE FROM reference_countries WHERE country_code IN ('NG','US')");
            $deleteUser = $pdo->prepare('DELETE FROM users WHERE id=:id');
            foreach ($ids as $id) {
                $deleteUser->execute(['id' => $id]);
            }
        }
    },
];
