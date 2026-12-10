# Phase 4 — Security Research Log

## Scope

This log records the standards and implementation guidance used to review profile publication, private media handling, session assurance and moderation. It is not a certification or a claim that every ASVS requirement has been independently verified.

## Primary references

1. **OWASP Application Security Verification Standard (ASVS) 5.0.0** — stable release published 30 May 2025. Used as the current application-security verification baseline. Official project: https://asvs.owasp.org/
2. **OWASP File Upload Cheat Sheet** — https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html
3. **NIST SP 800-63B-4** — https://pages.nist.gov/800-63-4/sp800-63b.html

## Findings applied

### Upload validation and storage
OWASP recommends a defense-in-depth upload pipeline: allow only required file types, validate actual content rather than trusting the client Content-Type, generate application-controlled filenames, impose byte limits, authorize uploaders, store files outside the web root, protect upload endpoints against CSRF, and use malware scanning or sandboxing when available.

For images, OWASP recommends decoding and re-encoding to an allowed format and stripping unnecessary metadata. It also cautions that re-encoding does not guarantee all malicious content is removed because the image processor itself parses untrusted input; the processor should be current, restricted to necessary formats, resource-limited and appropriately isolated. Manual review in a sandbox is recommended where resources permit.

**Implementation:** the platform accepts JPEG/PNG/WebP uploads, cross-checks fileinfo and image headers, enforces byte/dimension/pixel limits, uses GD to decode and re-encode JPEG, generates random storage keys, keeps files outside the web root, and exposes private previews only to assigned reviewers. Rights grants and media-review decisions are separate gates.

**Known limitation:** there is no external antivirus or malware-scanning integration. The admin action is named and documented as manual image-content inspection. Re-encoding and manual review are not represented as antivirus scanning. A scanner provider and its data-sharing/privacy implications require a separate decision.

### Authentication and verification
NIST SP 800-63B-4 requires replay-resistant one-time authenticator outputs to be accepted only once while valid, and account-level rate limiting for short OTP values. It also states that generating a new authentication secret must not reset the failed-attempt count.

**Implementation inherited from Phase 3:** TOTP replay protection and persistent account-wide MFA failure throttling are covered by Phase 3 integration tests. Phase 4 reuses those verified identity, session, MFA and RBAC services rather than introducing a second identity system.

### Public profile and media projection
The public profile read model is an explicit DTO. Internal profile owner IDs, verification provider references, moderation notes, raw upload metadata, original filenames and private storage keys are not part of the public allow-list. Publication and delivery independently re-check current age/identity results, consent, jurisdiction, account status, rights, asset state and rendition integrity.

## Verification caveats

- Semgrep and Gitleaks are automated checks, not substitutes for manual threat modeling or an independent penetration test.
- CI does not certify cPanel storage permissions, GD build configuration, PHP memory limits, web-server upload limits, HTTPS, mail delivery, backups or production monitoring.
- The real verification vendor, jurisdictional legal review, privacy impact assessment, retention/erasure process and safeguarding controls remain external launch gates.
