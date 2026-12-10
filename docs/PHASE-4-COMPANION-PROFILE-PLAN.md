# Phase 4 — Companion Profiles, Media Rights and Moderation

## Objective
Deliver a secure, consent-governed companion profile domain and staff moderation workflow. This phase builds on Phase 3 identity/access; public discovery and public media routes are delivered in Phase 5.

## Implemented domain
- Companion-owned profile create/edit/draft/submit/withdraw.
- Server-side ownership and scoped authorization for profiles, revisions, media, rights grants and moderation cases.
- Immutable submitted profile revisions bound to SHA-256 content hashes.
- Separate account state, age-assurance result, identity proofing, profile ownership, publication consent and media rights.
- Private media intake with MIME/content validation, size/dimension/pixel limits, GD decode/re-encoding and safe JPEG staging.
- Owner-specific rights grants for exact purpose/channel; append-only rights grant/revocation events.
- Moderation queue, case assignment, approve/reject/request-changes/suspend/archive and reason-coded event history.
- Private reviewer media queue and case-authorized image preview.
- Controlled service categories and case-scoped category approval.
- Staff-governed VIP and Editor's Pick badges with expiry/audit; Verified is derived from latest current age and identity results.
- Jurisdiction decisions, versioned publication-consent events and explicit publication/unpublication history.
- Public profile query and DTO that expose only approved profile fields, categories, badges and safe rendition IDs when all current gates pass.

## Explicit exclusions
- No public booking, payment, checkout, rates, deposits or payment instructions.
- No raw identity documents, biometric templates, date of birth, private contact details, precise residential location or provider payloads in public records.
- No public profile publication before applicable age/identity checks, media rights, consent, legal eligibility and moderation approvals.
- No automated inference of availability, verification, exclusivity or premium status.
- No profile publication by staff without recorded authority and a valid moderation decision.
- No import of legacy V-Prive source, profiles, images or database data without documented rights and provenance.
- No antivirus provider has been integrated. Media is re-encoded and manually inspected; automated malware scanning remains an explicit deployment-risk decision.
- Public listing/detail routes, search, filters, SEO and public rendition handler are Phase 5.

## Lifecycle
DRAFT -> SUBMITTED -> IN_REVIEW -> CHANGES_REQUESTED -> SUBMITTED -> APPROVED -> PUBLISHED.
Exception states: REJECTED, SUSPENDED, WITHDRAWN, ARCHIVED.
Transitions are explicit and actor-authorized. A published profile becomes non-public when current age/identity eligibility, publication consent, jurisdiction, account state or required media rights are no longer valid.

## Security and privacy requirements
- Deny by default; every profile, revision, media asset, rights grant and moderation case uses object-level authorization.
- Companion can manage only their own profile and permitted assets; agency scope is explicit and cannot imply ownership.
- Reviewers require Phase 3 MFA-gated moderation permission and assigned case scope.
- Separate public projection queries from private operational tables; do not serialize database rows directly.
- Media originals stay outside the web root. Validate actual MIME and image headers, dimensions and size; randomize storage names; reject SVG/HTML and executable formats; re-encode image content.
- Generate metadata-stripped renditions; remove EXIF/GPS; serve via controlled public rendition handler only after publication.
- Rights withdrawal blocks preview/public delivery for the grant and suspends any published profile linked to that grant.
- CSRF, same-origin validation, upload size limits, path traversal protections and no-store/private cache controls are mandatory.
- No external image or verification provider is selected in this phase.
- Retention/deletion rules must align with Phase 0 privacy decisions and future privacy/erasure workflows.

## Migration
Implemented in `database/migrations/20261210130000_create_companion_profile_domain.php`, using InnoDB, utf8mb4, explicit foreign keys and indexes. This migration includes profile/revision, agency affiliation, category, media asset/rendition, rights/audit, moderation, badge/audit, consent, compliance and publication tables.

## Release gates
Phase 4 engineering completion is separate from production launch. Legal/jurisdiction approval, provider/host validation, real identity verification, safeguarding review, media-rights proof, DPIA and cPanel deployment remain independent gates.
