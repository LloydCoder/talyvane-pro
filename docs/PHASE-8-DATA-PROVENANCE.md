# Phase 8 — Global Reference Data and Provenance

## Purpose

Reference datasets are technical inputs, not legal authorization. Every imported dataset must have a reproducible source record, immutable release identifier, checksum, retrieval timestamp, licence/attribution record, importer version and validation report. A successful import never activates a country, subdivision, service, payment method or legal entity.

## Source register

| Dataset | Preferred authority | Implementation and redistribution rule |
|---|---|---|
| Country and subdivision identifiers | ISO 3166 Maintenance Agency / ISO Online Browsing Platform | ISO states that country, currency and language code elements may be used free of charge. The paid Country Codes Collection is licensed for implementing ISO 3166 in a database; ISO says resale and further reproduction of that collection are not permitted. Do not scrape or bundle the paid collection. Store code elements with a source/version record and obtain subdivision names from suitable official national sources. |
| Currency identifiers | ISO 4217 | Use three-letter currency identifiers and numeric codes as identifiers, with minor-unit precision kept explicit. Do not republish ISO's licensed standard text or imply that a code alone proves a currency can be used for a transaction in a jurisdiction. |
| Locale and formatting metadata | Unicode CLDR | Pin a stable CLDR release; store its release number and Unicode licence/attribution. CLDR supplies locale identifiers and formatting conventions for dates, times, numbers and currencies. It is presentation metadata, not legal or tax guidance. |
| Time-zone rules | IANA Time Zone Database (tzdb) | Pin the tzdb release and source archive checksum. Government time-zone and daylight-saving rules can change with little notice; refreshes must be reviewed and tested. Preserve applicable notices and source metadata. |
| Phone numbering metadata | Google libphonenumber | If adopted, pin an exact release and comply with Apache-2.0, including required licence and NOTICE material. Phone-number validity is not proof of ownership, identity, residence or consent. |

## Required import manifest

Each import run must persist at least:

- dataset key and schema version;
- authoritative source URL and publisher;
- upstream release/version and retrieval timestamp (UTC);
- SHA-256 checksum of the exact source artifact;
- licence identifier, licence URL and required attribution text;
- importer name/version and code revision;
- record counts (read, accepted, rejected, changed);
- validation result and a non-sensitive error summary;
- operator identity and approval record for production promotion.

Retain the original artifact only where its licence permits retention and redistribution. Otherwise retain the checksum, source metadata, normalized permitted code elements and a reproducible acquisition procedure. Never put a third-party dataset into a public product bundle merely because it was downloadable.

## Data quality and change control

1. Import into staging; never overwrite the active reference snapshot in place.
2. Validate code shape, uniqueness, parent-child relationships, release compatibility and required fields.
3. Compare additions, removals and renames against the preceding release.
4. Require a human reviewer to approve production promotion.
5. Keep old snapshots addressable for historical records; do not silently rewrite historical booking, quote, tax or audit snapshots.
6. Record source and checksum for every normalized dataset and expose provenance to administrators.
7. A data correction or new release must not change jurisdiction policy status.

## Scope boundaries

- ISO codes identify geographic or currency concepts; they do not establish market permission.
- CLDR formatting data does not establish language rights, consumer disclosures or statutory translation compliance.
- tzdb rules do not establish a user's actual location.
- Phone metadata does not establish identity, age, residency or number ownership.
- Currency identifiers and minor-unit precision do not establish pricing, tax, exchange rates, payment acceptance or financial licensing.

## Official references

- ISO 3166: https://www.iso.org/iso-3166-country-codes.html
- ISO Country Codes Collection FAQ: https://www.iso.org/contact-iso.html
- ISO 4217: https://www.iso.org/standard/64758.html
- Unicode CLDR specification: https://www.unicode.org/reports/tr35/
- Unicode licensing policy: https://www.unicode.org/policies/licensing_policy.html
- IANA time-zone database: https://www.iana.org/time-zones
- Google libphonenumber: https://github.com/google/libphonenumber
- Apache License 2.0: https://www.apache.org/licenses/LICENSE-2.0

## Review status

This is an engineering source-selection and provenance policy, not legal advice or a representation that any dataset has already been imported, licensed for every distribution model, or approved for production. Before a dataset is bundled or resold, review its exact release and licence terms.
