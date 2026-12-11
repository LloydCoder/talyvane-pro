<?php

declare(strict_types=1);

namespace Talyvane\Globalization;

use Composer\InstalledVersions;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Locales;
use Symfony\Component\Intl\Timezones;
use libphonenumber\PhoneNumberUtil;
use Throwable;

final class ReferenceDataImporter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string, int|string> */
    public function sync(int $now): array
    {
        $intlVersion = InstalledVersions::getPrettyVersion('symfony/intl') ?? 'unknown';
        $phoneVersion = InstalledVersions::getPrettyVersion('giggsey/libphonenumber-for-php-lite') ?? 'unknown';
        $tzdbVersion = timezone_version_get();
        $importedAt = gmdate('Y-m-d H:i:s', $now);
        $phoneUtil = PhoneNumberUtil::getInstance();
        $instant = new DateTimeImmutable('@' . $now);

        $countries = $this->buildCountries();
        $currencies = $this->buildCurrencies($instant);
        $locales = $this->buildLocales();
        $timezones = $this->buildTimezones();
        $phoneRegions = $this->buildPhoneRegions($phoneUtil);

        $this->pdo->beginTransaction();
        try {
            $countrySource = $this->source(
                'COUNTRIES_CLDR',
                'Symfony Intl / Unicode CLDR',
                'https://symfony.com/doc/current/components/intl.html',
                $intlVersion,
                'MIT; Unicode-3.0',
                $countries,
                ['package_version' => $intlVersion],
                $importedAt
            );
            $currencySource = $this->source(
                'CURRENCIES_CLDR',
                'Symfony Intl / Unicode CLDR (ISO 4217-derived metadata)',
                'https://symfony.com/doc/current/components/intl.html',
                $intlVersion,
                'MIT; Unicode-3.0',
                $currencies,
                ['package_version' => $intlVersion, 'authority_import_required' => 'SIX_ISO4217'],
                $importedAt
            );
            $localeSource = $this->source(
                'LOCALES_CLDR',
                'Symfony Intl / Unicode CLDR',
                'https://cldr.unicode.org/',
                $intlVersion,
                'Unicode-3.0',
                $locales,
                ['package_version' => $intlVersion, 'language_tag_profile' => 'language[-Script][-REGION]'],
                $importedAt
            );
            $timezoneSource = $this->source(
                'TIMEZONES_PHP_TZDB',
                'PHP DateTimeZone / IANA tzdb',
                'https://www.iana.org/time-zones',
                $tzdbVersion,
                'IANA tzdb notice',
                $timezones,
                ['timezone_version_get' => $tzdbVersion],
                $importedAt
            );
            $phoneSource = $this->source(
                'PHONE_REGIONS_LIBPHONENUMBER',
                'libphonenumber-for-php metadata',
                'https://github.com/giggsey/libphonenumber-for-php',
                $phoneVersion,
                'Apache-2.0',
                $phoneRegions,
                ['package_version' => $phoneVersion, 'numbering_plan' => 'ITU-T E.164'],
                $importedAt
            );

            $this->upsertCountries($countries, $countrySource, $importedAt);
            $this->upsertCurrencies($currencies, $currencySource, $importedAt);
            $this->upsertLocales($locales, $localeSource, $importedAt);
            $this->upsertTimezones($timezones, $timezoneSource, $importedAt, $tzdbVersion);
            $this->upsertPhoneRegions($phoneRegions, $phoneSource, $importedAt);
            $this->pdo->exec(
                'UPDATE reference_countries c
                 LEFT JOIN reference_phone_regions p ON p.region_code = c.country_code
                 SET c.calling_code = p.calling_code'
            );
            $deprecateCountries = $this->pdo->prepare(
                "UPDATE jurisdictions j
                 INNER JOIN reference_countries c ON c.country_code = j.country_code
                 SET j.status = 'DEPRECATED', j.updated_at = :updated
                 WHERE j.jurisdiction_type = 'COUNTRY' AND c.is_current = 0"
            );
            $deprecateCountries->execute(['updated' => $importedAt]);
            $this->upsertCountryJurisdictions($countries, $importedAt);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return [
            'countries' => count($countries),
            'currencies' => count($currencies),
            'locales' => count($locales),
            'time_zones' => count($timezones),
            'phone_regions' => count($phoneRegions),
            'timezone_database_version' => $tzdbVersion,
            'symfony_intl_version' => $intlVersion,
            'libphonenumber_version' => $phoneVersion,
        ];
    }

    /** @return list<array{country_code:string,alpha3_code:string,numeric_code:string,display_name:string}> */
    private function buildCountries(): array
    {
        $rows = [];
        foreach (Countries::getCountryCodes() as $code) {
            try {
                $alpha3 = Countries::getAlpha3Code($code);
                $numeric = (string) Countries::getNumericCode($code);
                $name = Countries::getName($code, 'en');
            } catch (Throwable) {
                continue;
            }
            if (!preg_match('/^[A-Z]{2}$/D', $code)
                || !preg_match('/^[A-Z]{3}$/D', $alpha3)
                || !preg_match('/^[0-9]{3}$/D', $numeric)
                || !is_string($name) || $name === '') {
                continue;
            }
            $rows[] = [
                'country_code' => $code,
                'alpha3_code' => $alpha3,
                'numeric_code' => $numeric,
                'display_name' => mb_substr($name, 0, 128, 'UTF-8'),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['country_code'], $b['country_code']));
        return $rows;
    }

    /** @return list<array{currency_code:string,numeric_code:string,display_name:string,fraction_digits:?int,rounding_increment:int,is_current:int}> */
    private function buildCurrencies(DateTimeImmutable $instant): array
    {
        $rows = [];
        foreach (Currencies::getCurrencyCodes() as $code) {
            try {
                $numeric = str_pad((string) Currencies::getNumericCode($code), 3, '0', STR_PAD_LEFT);
                $name = Currencies::getName($code, 'en');
                $digits = Currencies::getFractionDigits($code);
                $rounding = Currencies::getRoundingIncrement($code);
                $current = Currencies::isValidInAnyCountry($code, true, true, $instant);
            } catch (Throwable) {
                continue;
            }
            if (!preg_match('/^[A-Z]{3}$/D', $code)
                || !preg_match('/^[0-9]{3}$/D', $numeric)
                || !is_string($name) || $name === '') {
                continue;
            }
            $rows[] = [
                'currency_code' => $code,
                'numeric_code' => $numeric,
                'display_name' => mb_substr($name, 0, 128, 'UTF-8'),
                'fraction_digits' => $digits < 0 ? null : $digits,
                'rounding_increment' => max(0, $rounding),
                'is_current' => $current ? 1 : 0,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['currency_code'], $b['currency_code']));
        return $rows;
    }

    /** @return list<array{locale_tag:string,language_code:string,script_code:?string,region_code:?string,display_name:string}> */
    private function buildLocales(): array
    {
        $rows = [];
        foreach (Locales::getLocales() as $icuLocale) {
            $tag = LocaleTag::canonicalize(str_replace('_', '-', $icuLocale));
            if ($tag === null) {
                continue;
            }
            try {
                $name = Locales::getName($icuLocale, 'en');
            } catch (Throwable) {
                continue;
            }
            if (!is_string($name) || $name === '') {
                continue;
            }
            $parts = explode('-', $tag);
            $language = $parts[0];
            $script = null;
            $region = null;
            foreach (array_slice($parts, 1) as $part) {
                if (strlen($part) === 4) {
                    $script = $part;
                } elseif (strlen($part) === 2 || strlen($part) === 3) {
                    $region = $part;
                }
            }
            $rows[$tag] = [
                'locale_tag' => $tag,
                'language_code' => $language,
                'script_code' => $script,
                'region_code' => $region,
                'display_name' => mb_substr($name, 0, 128, 'UTF-8'),
            ];
        }
        ksort($rows);
        return array_values($rows);
    }

    /** @return list<array{timezone_id:string,canonical_timezone_id:string,display_name:string,country_code:?string,is_alias:int}> */
    private function buildTimezones(): array
    {
        $rows = [];
        $canonicalIds = DateTimeZone::listIdentifiers(DateTimeZone::ALL);
        foreach (Timezones::getIds() as $timezoneId) {
            if (!in_array($timezoneId, $canonicalIds, true)) {
                continue;
            }
            try {
                $name = Timezones::getName($timezoneId, 'en');
                $country = Timezones::getCountryCode($timezoneId);
            } catch (Throwable) {
                $name = $timezoneId;
                $country = null;
            }
            if (!is_string($name) || $name === '') {
                $name = $timezoneId;
            }
            $countryCode = is_string($country) && Countries::exists($country) ? $country : null;
            $rows[] = [
                'timezone_id' => $timezoneId,
                'canonical_timezone_id' => $timezoneId,
                'display_name' => mb_substr($name, 0, 128, 'UTF-8'),
                'country_code' => $countryCode,
                'is_alias' => 0,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['timezone_id'], $b['timezone_id']));
        return $rows;
    }

    /** @return list<array{region_code:string,calling_code:int}> */
    private function buildPhoneRegions(PhoneNumberUtil $phoneUtil): array
    {
        $rows = [];
        foreach ($phoneUtil->getSupportedRegions() as $region) {
            if (!preg_match('/^[A-Z]{2}$/D', $region) || !Countries::exists($region)) {
                continue;
            }
            $callingCode = $phoneUtil->getCountryCodeForRegion($region);
            if ($callingCode < 1 || $callingCode > 999) {
                continue;
            }
            $rows[] = ['region_code' => $region, 'calling_code' => $callingCode];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['region_code'], $b['region_code']));
        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $metadata
     */
    private function source(
        string $datasetKey,
        string $sourceName,
        string $sourceUrl,
        string $sourceVersion,
        string $license,
        array $rows,
        array $metadata,
        string $importedAt
    ): string {
        $normalized = $rows;
        foreach ($normalized as &$row) {
            ksort($row);
        }
        unset($row);
        $json = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $checksum = hash('sha256', $json);
        $id = self::uuid();
        $query = $this->pdo->prepare(
            'INSERT INTO reference_data_sources
             (id, dataset_key, source_name, source_url, source_version, license_identifier,
              checksum_sha256, importer_version, row_count, metadata_json, imported_at)
             VALUES (:id, :dataset, :name, :url, :version, :license, :checksum, :importer, :count, :metadata, :imported)
             ON DUPLICATE KEY UPDATE row_count = VALUES(row_count),
                 metadata_json = VALUES(metadata_json), importer_version = VALUES(importer_version),
                 imported_at = VALUES(imported_at)'
        );
        $query->execute([
            'id' => $id,
            'dataset' => $datasetKey,
            'name' => $sourceName,
            'url' => $sourceUrl,
            'version' => $sourceVersion,
            'license' => $license,
            'checksum' => $checksum,
            'importer' => '1.0.0',
            'count' => count($rows),
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'imported' => $importedAt,
        ]);
        $lookup = $this->pdo->prepare(
            'SELECT id FROM reference_data_sources
             WHERE dataset_key = :dataset AND source_version = :version AND checksum_sha256 = :checksum LIMIT 1'
        );
        $lookup->execute(['dataset' => $datasetKey, 'version' => $sourceVersion, 'checksum' => $checksum]);
        $sourceId = $lookup->fetchColumn();
        if (!is_string($sourceId)) {
            throw new \RuntimeException('Reference data source record could not be resolved.');
        }
        return $sourceId;
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsertCountries(array $rows, string $sourceId, string $importedAt): void
    {
        $this->pdo->exec('UPDATE reference_countries SET is_current = 0');
        $query = $this->pdo->prepare(
            'INSERT INTO reference_countries
             (country_code, alpha3_code, numeric_code, display_name, calling_code, is_current, source_id, imported_at)
             VALUES (:code, :alpha3, :numeric, :name, NULL, 1, :source, :imported)
             ON DUPLICATE KEY UPDATE alpha3_code = VALUES(alpha3_code), numeric_code = VALUES(numeric_code),
                 display_name = VALUES(display_name), is_current = 1, source_id = VALUES(source_id),
                 imported_at = VALUES(imported_at)'
        );
        foreach ($rows as $row) {
            $query->execute([
                'code' => $row['country_code'],
                'alpha3' => $row['alpha3_code'],
                'numeric' => $row['numeric_code'],
                'name' => $row['display_name'],
                'source' => $sourceId,
                'imported' => $importedAt,
            ]);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsertCurrencies(array $rows, string $sourceId, string $importedAt): void
    {
        $this->pdo->exec('UPDATE reference_currencies SET is_current = 0');
        $query = $this->pdo->prepare(
            'INSERT INTO reference_currencies
             (currency_code, numeric_code, display_name, fraction_digits, rounding_increment,
              cash_fraction_digits, cash_rounding_increment, is_current, source_id, imported_at)
             VALUES (:code, :numeric, :name, :digits, :rounding, NULL, 0, :current, :source, :imported)
             ON DUPLICATE KEY UPDATE numeric_code = VALUES(numeric_code), display_name = VALUES(display_name),
                 fraction_digits = VALUES(fraction_digits), rounding_increment = VALUES(rounding_increment),
                 is_current = VALUES(is_current), source_id = VALUES(source_id), imported_at = VALUES(imported_at)'
        );
        foreach ($rows as $row) {
            $query->execute([
                'code' => $row['currency_code'],
                'numeric' => $row['numeric_code'],
                'name' => $row['display_name'],
                'digits' => $row['fraction_digits'],
                'rounding' => $row['rounding_increment'],
                'current' => $row['is_current'],
                'source' => $sourceId,
                'imported' => $importedAt,
            ]);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsertLocales(array $rows, string $sourceId, string $importedAt): void
    {
        $this->pdo->exec('UPDATE reference_locales SET is_current = 0');
        $query = $this->pdo->prepare(
            'INSERT INTO reference_locales
             (locale_tag, language_code, script_code, region_code, display_name, is_current, source_id, imported_at)
             VALUES (:tag, :language, :script, :region, :name, 1, :source, :imported)
             ON DUPLICATE KEY UPDATE language_code = VALUES(language_code), script_code = VALUES(script_code),
                 region_code = VALUES(region_code), display_name = VALUES(display_name), is_current = 1,
                 source_id = VALUES(source_id), imported_at = VALUES(imported_at)'
        );
        foreach ($rows as $row) {
            $query->execute([
                'tag' => $row['locale_tag'],
                'language' => $row['language_code'],
                'script' => $row['script_code'],
                'region' => $row['region_code'],
                'name' => $row['display_name'],
                'source' => $sourceId,
                'imported' => $importedAt,
            ]);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsertTimezones(array $rows, string $sourceId, string $importedAt, string $tzdbVersion): void
    {
        $this->pdo->exec('UPDATE reference_time_zones SET is_current = 0');
        $query = $this->pdo->prepare(
            'INSERT INTO reference_time_zones
             (timezone_id, canonical_timezone_id, display_name, country_code, is_alias, is_current, tzdb_version, source_id, imported_at)
             VALUES (:id, :canonical, :name, :country, 0, 1, :tzdb, :source, :imported)
             ON DUPLICATE KEY UPDATE canonical_timezone_id = VALUES(canonical_timezone_id),
                 display_name = VALUES(display_name), country_code = VALUES(country_code), is_alias = 0, is_current = 1,
                 tzdb_version = VALUES(tzdb_version), source_id = VALUES(source_id), imported_at = VALUES(imported_at)'
        );
        foreach ($rows as $row) {
            $query->execute([
                'id' => $row['timezone_id'],
                'canonical' => $row['canonical_timezone_id'],
                'name' => $row['display_name'],
                'country' => $row['country_code'],
                'tzdb' => $tzdbVersion,
                'source' => $sourceId,
                'imported' => $importedAt,
            ]);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsertPhoneRegions(array $rows, string $sourceId, string $importedAt): void
    {
        $this->pdo->exec('UPDATE reference_phone_regions SET is_current = 0');
        $query = $this->pdo->prepare(
            'INSERT INTO reference_phone_regions (region_code, calling_code, is_current, source_id, imported_at)
             VALUES (:region, :calling, 1, :source, :imported)
             ON DUPLICATE KEY UPDATE calling_code = VALUES(calling_code), is_current = 1,
                 source_id = VALUES(source_id), imported_at = VALUES(imported_at)'
        );
        foreach ($rows as $row) {
            $query->execute([
                'region' => $row['region_code'],
                'calling' => $row['calling_code'],
                'source' => $sourceId,
                'imported' => $importedAt,
            ]);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsertCountryJurisdictions(array $rows, string $now): void
    {
        foreach ($rows as $row) {
            $query = $this->pdo->prepare(
                'SELECT id, jurisdiction_type, source_key FROM jurisdictions
                 WHERE jurisdiction_code = :code LIMIT 1 FOR UPDATE'
            );
            $query->execute(['code' => $row['country_code']]);
            $existing = $query->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                if ($existing['jurisdiction_type'] !== 'COUNTRY' || $existing['source_key'] !== 'ISO3166-1') {
                    throw new \RuntimeException('A reference country code conflicts with an existing custom jurisdiction.');
                }
                $this->pdo->prepare(
                    "UPDATE jurisdictions SET status = 'ACTIVE', updated_at = :updated
                     WHERE id = :id"
                )->execute(['updated' => $now, 'id' => $existing['id']]);
                continue;
            }
            $this->pdo->prepare(
                "INSERT INTO jurisdictions
                 (id, jurisdiction_code, jurisdiction_type, country_code, parent_id,
                  source_key, source_code, status, created_at, updated_at)
                 VALUES (:id, :code, 'COUNTRY', :country, NULL, 'ISO3166-1', :source_code, 'ACTIVE', :created, :updated)"
            )->execute([
                'id' => self::uuid(),
                'code' => $row['country_code'],
                'country' => $row['country_code'],
                'source_code' => $row['country_code'],
                'created' => $now,
                'updated' => $now,
            ]);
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
