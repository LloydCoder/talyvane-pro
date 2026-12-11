<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Globalization\ReferenceDataImporter;
use Talyvane\Market\MarketPolicyService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'global reference data imports are versioned idempotent and never activate markets' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        $policyCountBefore = (int) $pdo->query('SELECT COUNT(*) FROM market_service_policy_current')->fetchColumn();
        $sourceCountBefore = (int) $pdo->query('SELECT COUNT(*) FROM reference_data_sources')->fetchColumn();
        $importer = new ReferenceDataImporter($pdo);
        $first = $importer->sync(time());
        $sourceCountAfterFirst = (int) $pdo->query('SELECT COUNT(*) FROM reference_data_sources')->fetchColumn();
        $second = $importer->sync(time() + 1);
        $sourceCountAfterSecond = (int) $pdo->query('SELECT COUNT(*) FROM reference_data_sources')->fetchColumn();

        foreach (['countries', 'currencies', 'locales', 'time_zones', 'phone_regions'] as $dataset) {
            if (!is_int($first[$dataset] ?? null) || $first[$dataset] < 20
                || ($second[$dataset] ?? null) !== $first[$dataset]) {
                throw new RuntimeException('Reference data importer did not produce a stable ' . $dataset . ' catalog.');
            }
        }
        if ($sourceCountAfterSecond !== $sourceCountAfterFirst
            || $sourceCountAfterFirst < $sourceCountBefore + 5) {
            throw new RuntimeException('Reference data source versions must be checksum-deduplicated and recorded.');
        }

        $country = $pdo->query(
            "SELECT alpha3_code, numeric_code, calling_code, is_current
             FROM reference_countries WHERE country_code='NG' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!is_array($country) || $country['alpha3_code'] !== 'NGA'
            || $country['numeric_code'] !== '566' || (int) $country['calling_code'] !== 234
            || (int) $country['is_current'] !== 1) {
            throw new RuntimeException('Nigeria reference metadata must match the ISO/phone catalog values.');
        }

        $currency = $pdo->query(
            "SELECT fraction_digits, is_current FROM reference_currencies WHERE currency_code='NGN' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!is_array($currency) || (int) $currency['fraction_digits'] !== 2) {
            throw new RuntimeException('NGN must retain its CLDR-derived minor-unit metadata.');
        }

        $timezone = $pdo->query(
            "SELECT is_current FROM reference_time_zones WHERE timezone_id='Africa/Lagos' LIMIT 1"
        )->fetchColumn();
        if ((int) $timezone !== 1) {
            throw new RuntimeException('Africa/Lagos must be present as a current IANA timezone identifier.');
        }

        $phoneRegion = $pdo->query(
            "SELECT calling_code FROM reference_phone_regions WHERE region_code='NG' LIMIT 1"
        )->fetchColumn();
        if ((int) $phoneRegion !== 234) {
            throw new RuntimeException('Nigeria phone metadata must use calling code 234.');
        }

        if ((new MarketPolicyService($pdo))->isEnabled('NG', 'BOOKING', time())) {
            throw new RuntimeException('Reference-data import must never activate a market service.');
        }
        $policyCountAfter = (int) $pdo->query('SELECT COUNT(*) FROM market_service_policy_current')->fetchColumn();
        if ($policyCountAfter !== $policyCountBefore) {
            throw new RuntimeException('Reference-data import must not create market policy state.');
        }
    },
];
