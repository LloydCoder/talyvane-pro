# Security, Privacy and Safeguarding Baseline

## Verification standard
Use stable OWASP ASVS 5.0.0 as the testable application-security baseline. OWASP Top 10 is an awareness taxonomy, not a substitute for control requirements. Map selected ASVS requirements to tests and evidence; do not claim certification without verification.

## Identity and access
Password hashing with PHP password_hash and rehash policy; mandatory MFA for Super Admin and privileged staff; protected recovery codes; Secure/HttpOnly/SameSite cookies; session rotation and revocation; idle/absolute expiry; authentication rate limits; RBAC plus object-level authorization on every record, file, action and export; step-up MFA and dual approval for sensitive changes; no shared admin accounts.

## Application security
Prepared statements; output encoding; strict validation; CSRF on all state changes; upload allowlists and content inspection; image decode/re-encode; path traversal defence; random filenames; quarantine/malware scan; SSRF protection for URL fetches; signed/timestamped/replay-resistant webhooks; idempotency; safe errors; secrets outside web root; HTTPS/security headers; pinned dependencies; vulnerability and licence scanning; secret scanning; SBOM and signed releases where practical.

## Privacy
For each processing activity document purpose, lawful basis, data categories, recipients, location, retention and data-subject rights. Minimise fields. Separate identity/age evidence from public profile data. Complete DPIA before high-risk processing such as identity checks, sensitive profiling, precise location or large-scale monitoring. Use processor agreements and transfer assessments. Implement access, correction, objection, portability, restriction and deletion where applicable. No sensitive personal data in analytics, ordinary logs, email subjects or URLs.

## Safeguarding
Adult-only participation and risk-proportionate age assurance. Identity, age, profile ownership and media publication permissions are separate states. Companion may refuse requests, pause/remove profile, withdraw media permission and report safety concerns. Confidential incident intake and trained human review. Escalation for imminent danger, coercion, exploitation, trafficking, underage risk, stalking, image abuse and threats. No penalty/ranking reduction for declining. No precise live location or private accommodation exposure. Anti-retaliation, restricted case access and immutable access logs. Reporting is not a substitute for emergency services.

## Threat model
Assets: identities, verification evidence, private locations, profile images, safety reports, client records, credentials, payment records, legal approvals and admin authority.
Actors: abusive clients, malicious insiders, compromised staff, scraping operators, extortionists, stalkers, fraudsters, hostile uploaders and supply-chain attackers.
Priority threats: account takeover; privilege escalation; ID/media theft; doxxing; non-consensual publication; location inference; verification bypass; insider export; harassment/coercion; payment fraud; malicious upload; cross-agency access; logs/backups leaking restricted data.

## Incident response
Define severity, triage owner, evidence preservation, containment, access revocation, affected-data assessment, legal notification decision, user communications, recovery and post-incident review. Rehearse restore and restricted-data breach scenarios before launch.

## Accessibility/resilience
Target WCAG 2.2 AA. Keyboard and screen-reader support, focus management, reduced motion, accessible errors and responsive layout. Rate-limit expensive endpoints, bound uploads/jobs, monitor capacity and fail closed on legal and permission checks.

Every control maps to a test, owner, result and date. No claim of ASVS compliance, penetration testing, privacy compliance or safeguarding certification without independent evidence.
