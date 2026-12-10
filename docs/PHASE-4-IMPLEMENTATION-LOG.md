# Phase 4 — Implementation Log

## Status

Phase 4 was merged to `main` in PR #7 (squash merge `4fb5b8335e0e49dd5a38265198c1564155a02608`). The merged head passed PHP 8.5 and 8.6 CI with 80 tests and 0 failures on each version, application preflight, DB connectivity and route/asset smoke tests. Semgrep and full-history Gitleaks passed. No unresolved review threads remained.

This confirms engineering completion of Phase 4, not production launch approval. External legal, privacy, safeguarding, provider and cPanel gates remain separate.

## Implemented

- MFA-gated aggregate admin overview with role-aware navigation.
- Verification queue and assignment/review operations reused from Phase 3 verification records.
- Companion-owned profile draft, edit, submit, revision and withdrawal services.
- Immutable submitted snapshots, revision hashes, moderation cases and append-only moderation/publication history.
- Owner-scoped agency affiliations and case-scoped profile moderation assignments.
- Explicit versioned publication consent with immediate withdrawal handling.
- Jurisdiction decisions and append-only compliance events.
- Nine controlled service categories and reviewer approval workflow.
- Staff-governed VIP and Editor's Pick badges with expiry and audit; Verified is derived from current age + identity verification.
- Private image upload intake, allow-listed MIME validation, dimension/size/pixel caps, GD re-encoding and metadata removal.
- Asset-specific publication rights grants, revocation, and append-only media-rights events.
- Case-scoped media review queue, reviewer-only private preview, manual content inspection, media approval and safe public rendition creation.
- Publication gate validates active account/email, latest age and identity results, publication consent, approved moderation revision, jurisdiction approval, current owner-bound media rights, asset retention, and approved rendition existence.
- Explicit public profile DTO/query with allow-listed fields, current eligibility checks, approved categories, badges and media.
- Companion portal and admin profile/media moderation pages use session validation, CSRF and same-origin checks.
- Public content policy rejects direct contact data, social handles, URLs and precise street addresses.

## Migrations

- `20261210110000_create_identity_access_schema.php` — Phase 3 identity and verification base.
- `20261210130000_create_companion_profile_domain.php` — profile, revisions, affiliations, categories, media, rights, moderation, badge, consent, compliance and publication tables.
- `20261210140000_verification_operations.php` — assigned verification reviewer and dual-approval assignment requests.

The profile migration includes append-only media-rights and badge audit ledgers. Migration rollback tests now reverse dependent migrations in strict order and preserve shared migration history.

## Security decisions and limits

- Admin, companion and identity endpoints remain disabled by default.
- No raw identity evidence, biometric templates, DOB, private contact data, exact residential address, original filename or private storage key is returned in public projection.
- Public media originals never live under the document root.
- The media inspection action is explicitly manual; no antivirus provider or malware scanning service is integrated.
- The public profile and media routes are intentionally reserved for Phase 5.
- No public prices, rates, deposits, payment instructions or checkout exist.
- No legacy V-Prive source, media or profile records are imported.

## Verification

Earlier Phase 4 CI failures were reproduced and corrected:
1. Identity integration teardown omitted the verification-operations migration that owns a foreign key into `verification_cases`.
2. MigrationRunner integration assumed the shared ledger was empty and destroyed the ledger table, conflicting with the full migration suite.
3. Profile integration then collided with identity tables left behind by the failed teardown.

The tests now tear down migrations in reverse dependency order and assert only the migration row created by their own fixture. The final merged head was `c391ea3c4599480bfd3eb87fcae11a4483274920`; the merge commit is `4fb5b8335e0e49dd5a38265198c1564155a02608`.

## External production gates

- Real age/identity verification vendor and contractual approval.
- Jurisdiction-specific legal review and safeguarding sign-off.
- Privacy impact assessment, retention schedule and erasure workflow.
- Malware scanning provider decision if required by the deployment risk assessment.
- Private storage path, quotas, backups, permissions and actual cPanel host test.
- HTTPS, mail delivery, secrets management, monitoring and incident response.


## Phase 5 read-path hardening (2026-12-10)

The Phase 5 branch adds deterministic `created_at DESC, id DESC` tie-breaking to latest identity-verification lookups in the public profile and media-delivery read paths. A new positive-path MySQL integration test exercises a fully eligible published profile, approved category/media, public-field search, pagination, sitemap inclusion, JPEG rendition delivery and immediate media-rights revocation. The production malware-scanning provider remains unselected; media inspection is still manual.
