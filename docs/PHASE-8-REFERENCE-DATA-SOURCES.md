# Phase 8 — Reference Data Sources and Licence Register

This register defines the intended authoritative sources. The importer must record the actual upstream release/date and SHA-256 checksum at import time. Do not silently update data from an unversioned URL.

| Dataset | Preferred source | Use | Licence / attribution rule |
|---|---|---|---|
| Country codes | ISO 3166 Maintenance Agency / ISO 3166-1 | Alpha-2, alpha-3, numeric and status | Use the code identifiers; obtain display names from CLDR/Symfony Intl. Preserve ISO source/version metadata. |
| Subdivision codes | ISO 3166-2 Maintenance Agency | State/province/region codes | Import only codes with a recorded source version; custom local jurisdictions require explicit provenance. |
| Currency codes | SIX Group, ISO 4217 Maintenance Agency, current List One and historic List Three | Alpha, numeric, minor-unit and status metadata | Record SIX release date, file checksum and source URL; distinguish current from historic codes. |
| Language tags | IETF BCP 47 (RFC 5646) and IANA Language Subtag Registry | Canonical language/script/region/variant tags | Record IANA registry File-Date; do not invent tags. |
| Locale display data | Unicode CLDR, via Symfony Intl | Localized country, language, currency and locale names | Preserve Unicode/CLDR terms and notices. Symfony component code is MIT; bundled data retains its upstream Unicode/CLDR terms. |
| Time zones | IANA Time Zone Database (tzdb) | Canonical IANA zone IDs and rule version | Record tzdb release; preserve IANA notices. Store UTC instants and zone IDs, not fixed offsets. |
| Phone numbering | ITU-T E.164; libphonenumber metadata | Parse, validate and format international numbers | Use the maintained Apache-2.0 libphonenumber-for-php package and preserve its notices/metadata attribution. |

## Candidate implementation dependencies

- symfony/intl 8.2.x — MIT component code; PHP 8.4.1+; CLDR-derived data and Unicode notices must be retained.
- brick/math 0.14.x — MIT; arbitrary-precision decimal arithmetic for FX and tax calculations without binary floating-point drift.
- giggsey/libphonenumber-for-php-lite 9.0.x — Apache-2.0; PHP 8.1+; mbstring support required by package metadata.

The current currency catalog is CLDR-derived metadata for display and development. It is not a substitute for the authoritative SIX ISO 4217 List One/Three import; private price lists and live quote issuance must remain unavailable until that authority dataset is imported and verified. Exact dependency versions must be locked in composer.lock, installed with composer install, and checked by composer audit --locked. Do not use floating runtime downloads.

## Upstream references

- ISO 3166: https://www.iso.org/iso-3166-country-codes.html
- ISO 4217 maintenance agency: https://www.six-group.com/en/products-services/financial-information/data-standards.html
- BCP 47 / RFC 5646: https://www.rfc-editor.org/rfc/rfc5646
- IANA Language Subtag Registry: https://www.iana.org/assignments/language-subtag-registry/language-subtag-registry
- Unicode CLDR: https://cldr.unicode.org/
- Unicode data licence: https://www.unicode.org/copyright.html
- IANA Time Zone Database: https://www.iana.org/time-zones
- ITU-T E.164: https://www.itu.int/rec/T-REC-E.164
- Symfony Intl: https://symfony.com/doc/current/components/intl.html
- libphonenumber-for-php: https://github.com/giggsey/libphonenumber-for-php

## Import safety

- Reference data import is a maintenance action, not a market activation.
- Never insert APPROVED market policies during import.
- Preserve deprecated codes referenced by historical bookings and quotes.
- Do not delete currencies, locales or jurisdictions that are referenced by business records.
- Validate source checksums, schema, duplicates, parent relationships and effective dates before applying an import.
