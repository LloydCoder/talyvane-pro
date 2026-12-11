# Phase 3 — Identity and Access Research Log

Research snapshot: 10 December 2026. Sources are standards and official guidance. They guide the engineering baseline but do not determine the legal classification of Maison Privé or replace jurisdiction-specific counsel.

## Digital identity and authentication

### NIST SP 800-63-4 (July 2025)

NIST's current Digital Identity Guidelines supersede SP 800-63-3 and cover identity proofing, authentication, federation, assurance levels and lifecycle management. The companion volumes separate:
- SP 800-63A-4 — identity proofing and enrollment;
- SP 800-63B-4 — authentication and authenticator management;
- SP 800-63C-4 — federation and assertions.

NIST guidance is written for government digital identity systems. It is used here as a technical reference, not represented as a legal requirement for this private platform. SP 800-63B-4 requires at least 15 characters for single-factor passwords, permits a lower floor of eight only when the password is used as part of MFA, requires checking against a blocklist of common/compromised values, and disallows arbitrary composition rules. The implementation adopts a 15-character floor, no composition rules and a small local blocklist baseline; a maintained, broader compromised-password blocklist remains a production hardening item.

Sources:
- https://csrc.nist.gov/pubs/sp/800/63/4/final
- https://csrc.nist.gov/pubs/sp/800/63/a/4/final
- https://csrc.nist.gov/pubs/sp/800/63/b/4/final
- https://pages.nist.gov/800-63-4-Implementation-Resources/

### OWASP controls

- Password Storage Cheat Sheet recommends slow password hashing and identifies Argon2id as the preferred algorithm, with a minimum configuration of 19 MiB memory, two iterations and one degree of parallelism.
- Authentication Cheat Sheet distinguishes authentication from identity proofing and recommends generic responses, throttling and secure account recovery.
- Authorization Cheat Sheet recommends least privilege, deny-by-default and permission validation on every request.
- Session Management Cheat Sheet covers secure session identifiers, lifecycle, rotation and server-side session protections.
- CSRF Prevention Cheat Sheet recommends synchronizer tokens for stateful applications and treats SameSite as defence in depth, not a universal replacement.
- Forgot Password Cheat Sheet recommends uniform account-existence responses and cryptographically random, single-use, expiring reset tokens.

Sources:
- https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html
- https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
- https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html
- https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html
- https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
- https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html

### PHP session and password APIs

PHP provides standard password hashing, verification and rehash functions. Its session documentation recommends strict mode, HttpOnly and Secure cookies, SameSite settings and session ID regeneration after authentication/privilege changes. These are used rather than inventing a custom cryptographic primitive.

cPanel EasyApache 4 lists an `argon2` PHP extension option for supported PHP builds. That establishes package availability in the EasyApache catalogue, not that any particular shared-hosting account has the extension enabled. Argon2 support may be compiled into the PHP build rather than reported by `extension_loaded('argon2')`; validate the algorithm with `defined('PASSWORD_ARGON2ID')` and `password_algos()` in the selected domain's actual PHP runtime, and make preflight fail if it is absent.

Sources:
- https://docs.cpanel.net/ea4/php/php-options/
- https://www.php.net/manual/en/function.password-hash.php
- https://www.php.net/manual/en/function.password-verify.php
- https://www.php.net/manual/en/session.security.ini.php
- https://www.php.net/manual/en/session.security.management.php

### WebAuthn Level 3

W3C published Web Authentication Level 3 as a Recommendation on 25 August 2026. It provides origin-scoped public-key credentials and user-consented registration/authentication ceremonies. Passkeys are the preferred phishing-resistant path for privileged users, subject to browser and authenticator support.

Sources:
- https://www.w3.org/TR/webauthn-3/
- https://www.w3.org/news/2026/web-authentication-an-api-for-accessing-public-key-credentials-level-3-is-now-a-w3c-recommendation/

## Age assurance and identity proofing

### ICO guidance

The ICO describes age assurance as including self-declaration, estimation and verification methods. It emphasizes proportionality, accuracy, bias mitigation, transparency, data minimisation, purpose limitation, vendor due diligence and a route to challenge inaccurate results. The guidance is under review following UK legislative changes, so its status must be checked before a UK launch.

Sources:
- https://ico.org.uk/for-organisations/uk-gdpr-guidance-and-resources/childrens-information/childrens-code-guidance-and-resources/how-to-use-our-guidance-for-standard-one-best-interests-of-the-child/best-interests-framework/age-assurance/
- https://ico.org.uk/about-the-ico/what-we-do/information-commissions-opinions/age-assurance-for-the-children's-code/

### Ofcom — UK Online Safety Act

Ofcom's age-assurance guidance was updated 16 November 2026. For services within the relevant Online Safety Act scope, it describes highly effective age assurance methods for age-18 restrictions and states self-declaration is not sufficient for those duties. It also emphasizes privacy/data-protection compliance and records of age-assurance methods.

The project's legal classification is not determined by this research. Whether a specific Maison Privé deployment is a Part 3 user-to-user service, Part 5 provider of regulated provider pornographic content, another regulated service or outside a given duty depends on its actual functionality, content, business model and jurisdiction. Obtain specialist advice before launch; do not assume the Part 5 rules apply merely because the product is adult-only.

Source:
- https://www.ofcom.org.uk/online-safety/protecting-children/age-assurance

## Design decisions resulting from research

1. Authentication is not identity proofing.
2. Age assurance and identity proofing are separate workflows and records.
3. Age assurance should return the minimum necessary eligibility claim; raw ID images, DOB and biometric templates are not retained by default.
4. A verification provider is not selected until operating entity, launch jurisdictions, service classification, DPIA, processor terms, data residency and deletion guarantees are reviewed.
5. Provider callbacks must be authenticated, bound to the correct case, time-bounded, replay-resistant and idempotent.
6. Argon2id is a required PHP runtime capability; preflight blocks if it is unavailable. cPanel EasyApache 4 lists an `argon2` PHP extension package, but actual host availability is unconfirmed.
7. Privileged staff use mandatory MFA; WebAuthn/passkeys are preferred.
8. Browser sessions are opaque and server-side; JWTs are not the default browser session mechanism.
9. Every access check is deny-by-default and object-scoped.
10. Users must be able to challenge inaccurate age/identity decisions and request human review where appropriate.
11. No identity/age evidence is committed to this public GitHub repository.

## Existing project legal baseline

Phase 0 already records the Nigeria Data Protection Act 2023 and NDPC GAID 2025, cross-border transfer considerations, DPIA triggers, retention, data subject rights and processor governance. The target operating jurisdictions remain unconfirmed, so no vendor, lawful basis or retention period is selected in this phase.

## Phase 3 implementation review — 10 December 2026

### Authentication and session assurance
- NIST SP 800-63-4 and SP 800-63B-4 remain the reference for authenticator lifecycle, verifier controls, rate limits and assurance terminology. The application calls its post-TOTP session "auth level 2"; this is an application permission tier and is not a claim of NIST certification.
- W3C Web Authentication Level 3 is a Recommendation, but the PHP implementation must use a vetted, maintained server library rather than custom CBOR/COSE parsing or signature verification.
- The web-auth/webauthn-lib Packagist listing reports version 5.3.18 published 4 December 2026, requiring PHP >=8.2, ext-json and ext-openssl plus CBOR, PKI and Symfony components. The signed upstream 5.3.18 release notes state that it fixes three security advisories, including the attestation-chain issue affecting versions 5.3.14–5.3.17. PR #27 installs and locks 5.3.18, implements pure-PHP registration and assertion ceremonies, and verifies negative and positive ceremony paths in MySQL integration tests. The exact PR head passed PHP 8.5/8.6 CI, Composer audit, Semgrep and full-history secret scanning. The remaining cPanel vendor deployment and actual host tests are deployment gates; TOTP remains supported alongside passkeys.
- PHP password hashing and password verification use native APIs. Argon2id support must be checked in the selected domain's runtime; a shared-hosting provider's general PHP version listing is not proof that Argon2id is enabled for this account.

### Age assurance and data protection
- Nigeria's Data Protection Act 2023 and NDPC GAID 2025 remain relevant if the operating entity or processing falls within their scope. Lawful basis, purpose limitation, data minimisation, retention, data-subject rights, security and international transfers require a project-specific assessment.
- The provider adapter is intentionally not tied to a vendor. The project has not selected a provider, established the launch countries or completed a DPIA; therefore no vendor credentials or live verification flow are enabled.
- Provider callback handling validates an HMAC signature and timestamp, binds the signed payload to provider and case identifiers, hashes the payload, rejects duplicate provider event IDs and stores no raw payload or identity evidence.

### Current online references
- NIST SP 800-63-4: https://csrc.nist.gov/pubs/sp/800/63/4/final
- NIST SP 800-63B-4: https://csrc.nist.gov/pubs/sp/800/63/b/4/final
- OWASP Authentication Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
- OWASP Authorization Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html
- OWASP Session Management Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html
- OWASP MFA Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Multifactor_Authentication_Cheat_Sheet.html
- OWASP Forgot Password Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
- W3C Web Authentication Level 3: https://www.w3.org/TR/webauthn-3/
- PHP password hashing: https://www.php.net/manual/en/function.password-hash.php
- Packagist WebAuthn library listing: https://packagist.org/packages/web-auth/webauthn-lib
- Package-health advisory summary: https://intel.aikido.dev/packages/packagist/web-auth-webauthn-lib
