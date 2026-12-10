# Phase 4 — Companion Profile Domain and Moderation

## Scope decision

Phase 4 is the owner-controlled companion profile, media-rights, moderation and publication-eligibility workstream. The admin shell and verification queue are included because they are required operational surfaces for this domain. Broader CMS/theme editing, private enquiry/concierge, account-directory and security-event investigation are deferred to their owning later phases; they are not silently treated as completed here.

## Implemented workstreams

### 4.0 — Phase 3 integration and threat model
- Reuse Phase 3 users, sessions, MFA assurance, RBAC and verification cases; do not duplicate identity records.
- Keep `IDENTITY_PUBLIC_ENDPOINTS_ENABLED`, `COMPANION_PORTAL_ENABLED` and `ADMIN_CONSOLE_ENABLED` disabled by default.
- Define data classification, explicit public projection and object-level authorization.

### 4.1 — Profile ownership and revision lifecycle
- One canonical profile per companion account.
- Owner-only draft creation/editing, submission and withdrawal.
- Immutable submitted revision snapshots with SHA-256 content binding.
- Explicit lifecycle state machine and moderation case per submitted revision.
- Content policy rejects direct contact details, URLs, social handles, phone-like strings and precise street addresses.

### 4.2 — Media intake, rights and review
- Private upload storage outside the web root, randomized UUID keys and restrictive filesystem permissions.
- JPEG/PNG/WebP allow-list, fileinfo + image-header cross-check, dimensions/pixel/byte limits, GD decode and JPEG re-encoding.
- Separate owner grant for the exact `PROFILE_PUBLICATION` purpose and `PUBLIC_PROFILE` channel.
- Append-only rights events; rights revocation blocks review/public delivery and suspends a published profile linked to the revoked grant.
- Case-scoped media review queue and private reviewer-only preview.
- Manual image-content inspection and approval; no external antivirus/scanner provider has been selected or represented as integrated.
- Safe public renditions remain outside the web root and are delivered only through a controlled service.

### 4.3 — Moderation and compliance
- MFA-gated global moderation and explicit case-scoped reviewer assignments.
- Reviewer candidate list includes only active, email-verified accounts with an active MFA factor.
- Approve, reject, request changes, suspend and archive operations with reason codes and append-only events.
- Separate jurisdiction decision and versioned publication-consent events.
- Category approval is case-scoped and transactional.
- Editorial VIP/Editor's Pick badges are staff-controlled, time-bounded and audited; Verified is derived from current age and identity checks, never self-assigned.

### 4.4 — Publication and public-safe projection
- Publication requires active verified account, latest current age and identity verification results, active publication consent, approved revision, approved jurisdiction, current owner-bound media rights, clean/approved retained assets, and generated public renditions.
- Public profile query returns an explicit allow-listed projection, approved categories, eligible badges and approved rendition identifiers only.
- Query-time gates fail closed when current verification, consent, jurisdiction, rights, retention or media eligibility is no longer valid.
- Public route and media delivery route are intentionally delivered in Phase 5 discovery, not exposed by this phase.

### 4.5 — Operational UI
- MFA-gated aggregate admin overview.
- Verification assignment/review queue.
- Companion profile portal for draft, submission, withdrawal, consent, media upload/rights and agency affiliation.
- Profile moderation queue with revision preview and reviewer assignment.
- Private media review queue with case-authorized previews and CSRF-protected actions.

## Deliberate deferrals
- WebAuthn/passkeys and real verification-provider onboarding.
- Automated third-party malware scanning; only re-encoding and manual content inspection exist in this phase.
- CMS/theme editor, translation workflow, private enquiry/concierge, full account directory, security-event search/export and advanced BI.
- Public discovery/listing/profile routes, search/filter UI, SEO and controlled public media route (Phase 5).
- Payment workflows, public prices/rates/deposits, checkout and payment instructions remain excluded.

## Exit criteria
- PHP lint and full unit/MySQL integration suite pass on PHP 8.5 and 8.6.
- MySQL migrations apply, reverse in dependency order in tests, and reapply cleanly.
- Negative tests cover cross-owner reads/writes, MFA/permission boundaries, consent versioning/revocation, media rights and public content policy.
- Semgrep and full-history Gitleaks pass.
- Open PR review threads are resolved; PR #7 is merged.
- Production remains disabled pending real provider, legal, privacy, safeguarding, storage and cPanel gates.
