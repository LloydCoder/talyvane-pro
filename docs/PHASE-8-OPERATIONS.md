# Phase 8 — Operations Runbook

## Purpose and safety boundary

This runbook covers the Phase 8 jurisdiction policy and reference-data administration endpoints. Reference data is descriptive metadata only. It never authorizes a service, payment provider, legal entity, or market.

All policy and reference-data operations require:
- an active, verified administrator account;
- an MFA-authenticated session created within the previous five minutes;
- the exact permission for the requested operation;
- CSRF validation and a same-origin HTTPS request in production.

The implementation deliberately separates three actors for reference-data promotion: the importer, the independent reviewer, and the promoter. Jurisdiction policy approval requires a creator and a different approver. Policy approval and provider approval remain separate controls.

## Endpoints

All endpoints are registered only when \`ADMIN_CONSOLE_ENABLED=true\`.

### Jurisdiction policies

- \`GET /admin/jurisdiction/policies\` — list the latest 100 policies.
- \`POST /admin/jurisdiction/policies\` — create a draft.
- \`POST /admin/jurisdiction/policies/{policy_id}/submit\` — submit a creator-owned draft for independent review.
- \`POST /admin/jurisdiction/policies/{policy_id}/approve\` — independently approve a pending policy and supersede prior approved versions for that exact scope.
- \`POST /admin/jurisdiction/policies/{policy_id}/suspend\` — suspend an approved policy.
- \`POST /admin/jurisdiction/policies/{policy_id}/expire\` — explicitly expire an approved policy once its effective window or evidence expiry has elapsed.

Draft fields:
- \`jurisdiction_code\`: ISO alpha-2 country code or ISO 3166-2 subdivision code.
- \`jurisdiction_level\`: \`COUNTRY\` or \`SUBDIVISION\`, consistent with the code.
- \`service_code\`: exact service identifier, e.g. \`PROFILE_PUBLICATION\`, \`BOOKING\`, or \`PAYMENTS\`.
- \`effective_from\`, optional \`effective_until\`, \`evidence_expires_at\`: UTC \`YYYY-MM-DD HH:MM:SS\`.
- \`legal_evidence_reference\`: controlled evidence-vault reference, not a legal opinion pasted into the database.
- \`reason\`: bounded audit reason.

A country policy never authorizes its subdivisions. A subdivision policy never authorizes its parent. A missing, ambiguous, suspended, future, expired, incomplete or unreviewed policy denies.

### Reference datasets

- \`GET /admin/reference-data/imports\` — list the latest 100 imports.
- \`POST /admin/reference-data/imports\` — multipart upload with \`source_artifact\` and \`records_json\`, plus the manifest fields below.
- \`POST /admin/reference-data/imports/{import_id}/approve\` — independent reviewer approval.
- \`POST /admin/reference-data/imports/{import_id}/promote\` — promotion by a third administrator, distinct from both importer and reviewer.

Supported \`dataset_key\` values:
- \`COUNTRY\`: ISO alpha-2, alpha-3, numeric code elements and optional default currency/language tag.
- \`SUBDIVISION\`: ISO 3166-2 code, country, optional parent, official name and type.
- \`CURRENCY\`: ISO 4217 code, numeric identifier, minor-unit precision, status (CURRENT/HISTORIC/FUND), optional validity dates, display name/symbol and cash-rounding increment/mode.
- \`LOCALE_LABEL\`: CLDR-style localized language, territory or currency display names keyed by display locale and target code.
- \`LOCALE\`: BCP 47 locale and language tags, optional territory.
- \`TIMEZONE\`: IANA time-zone identifier.
- \`PHONE\`: country code and international calling code.

Required manifest fields:
- dataset_mode: SNAPSHOT replaces the active dataset for that type; DELTA applies only the supplied records.
- \`schema_version\`
- \`source_url\`
- \`source_publisher\`
- \`upstream_release\`
- \`retrieved_at\` (UTC \`YYYY-MM-DD HH:MM:SS\`)
- \`source_sha256\` (SHA-256 of the exact uploaded source artifact)
- \`license_id\`
- \`license_url\`
- \`attribution_text\`
- \`importer_version\`
- \`source_revision\`

The uploaded source artifact is hashed and discarded; the application stores normalized staging records and provenance metadata, not a copy of the upstream file. Invalid records, duplicate record keys, unsupported fields, checksum mismatches, unknown time zones and invalid code shapes are rejected. Historic/fund currencies and currencies outside their validity window remain inactive. The phone helper currently normalizes strict E.164 syntax only; it does not validate national numbering-plan ranges, assignment or reachability. Promotion is transactional. A subdivision or phone metadata record cannot be promoted until its country reference exists.

## Source and licence controls

- ISO states that country, currency and language code elements may be used free of charge. The paid ISO Country Codes Collection is not permitted for resale or further reproduction. Do not scrape or redistribute that collection. Obtain subdivision names from appropriate official national sources and country names from UN sources. See [ISO 3166](https://www.iso.org/iso-3166-country-codes.html) and [ISO's collection FAQ](https://www.iso.org/contact-iso.html).
- Use a pinned stable CLDR release for locale and formatting data. CLDR 49 was released 22 October 2026; retain the Unicode licence and attribution required for the exact data release. CLDR is not legal or tax guidance. See [CLDR releases](https://cldr.unicode.org/index/downloads) and [Unicode licensing](https://www.unicode.org/policies/licensing_policy.html).
- Pin IANA tzdb releases and checksums. Government time-zone changes must be reviewed and regression-tested.
- If libphonenumber metadata is adopted, pin an exact version and include Apache-2.0 licence and NOTICE obligations. Phone-number validity is not identity, age, residence, ownership or consent.

Before promotion, the reviewer must inspect the source, publisher, licence, attribution, release, checksum, validation counts and change set. Never treat a code list as market authorization.

## cPanel upload configuration

The reference import endpoint accepts a source artifact up to 25 MiB and a \`records_json\` form field up to 5 MiB. Configure PHP \`upload_max_filesize\` and \`post_max_size\` to accommodate the combined request (for example, 25M and 32M respectively), subject to the host's own limits. Keep the PHP temporary upload directory outside public web access. The application does not persist the raw artifact.

## Operational release gates

Before activating any jurisdiction/service combination, obtain and record:
1. written jurisdiction-specific legal review for the actual entity and activity;
2. safeguarding, age-assurance and identity-verification decisions;
3. privacy and data-protection review, including DPIA where required;
4. payment provider and financial-services approval where applicable;
5. evidence that the relevant service, publication, booking and payment integrations are enabled only after exact-scope approval;
6. independent review of the source and ownership/licensing provenance for all deployed code, templates and assets.

No dataset import or policy approval should be interpreted as approval of a country, market, business model, or payment provider. No market is activated by this phase's schema or importer.
