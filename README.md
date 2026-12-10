# Talyvane Pro

A premium, modular PHP companionship and lifestyle platform featuring an elegant public experience, configurable themes, companion and client portals, private enquiries, concierge operations, administration, multilingual support, privacy, security and safeguarding controls.

## Project status

- Phase 0 — engineering discovery and requirements baseline closed.
- Phase 1 — engineering foundation merged to `main` in PR #2.
- Phase 2 — Maison Privé design system and public frontend foundation merged to `main` in PR #3; 34 tests passed on PHP 8.5 and 8.6, MySQL 8.4 integration and security scans passed.
- Phase 3 — merged to main in PR #5. Includes Argon2id, account lifecycle, verified-session assurance, TOTP MFA, persistent account-wide MFA failure throttling, scoped RBAC, age-verification services and gated identity endpoints. PHP 8.5/8.6, MySQL 8.4, Semgrep and Gitleaks passed. Public identity endpoints remain disabled by default; WebAuthn/passkeys, provider onboarding and host/legal launch gates remain open.
- Phase 4 — underway in draft PR #7. Initial admin shell and MFA-gated aggregate overview are implemented; remaining verification, account, security, profile/media, CMS/theme and enquiry modules are still pending.

This is an independent implementation. No historical V-Prive source or assets have been imported.

## Phase 0 documentation

- [Phase 0 charter](docs/PHASE-0-CHARTER.md)
- [IP ownership and provenance register](docs/IP-OWNERSHIP-AND-PROVENANCE.md)
- [Master product requirements](docs/MASTER-PRODUCT-REQUIREMENTS.md)
- [Legal, jurisdiction and payment gates](docs/LEGAL-JURISDICTION-AND-PAYMENT-GATES.md)
- [Architecture and data baseline](docs/ARCHITECTURE-AND-DATA-BASELINE.md)
- [Security, privacy and safeguarding baseline](docs/SECURITY-PRIVACY-SAFEGUARDING-BASELINE.md)
- [Benchmark and design decisions](docs/BENCHMARK-AND-DESIGN-DECISIONS.md)
- [Phase 0 decisions and exit register](docs/PHASE-0-DECISIONS-AND-EXIT-REGISTER.md)
- [Phase 0 forensic research log](docs/PHASE-0-RESEARCH-LOG.md)
- [Contributor and asset rights checklist](docs/CONTRIBUTOR-AND-ASSET-RIGHTS-CHECKLIST.md)

## Phase 1 documentation

- [Architecture decisions](docs/PHASE-1-ARCHITECTURE-DECISIONS.md)
- [Implementation log](docs/PHASE-1-IMPLEMENTATION-LOG.md)
- [Operations and deployment](docs/PHASE-1-OPERATIONS.md)
- [Exit checklist](docs/PHASE-1-EXIT-CHECKLIST.md)
- [Security operations](docs/PHASE-1-SECURITY-OPERATIONS.md)
- [Implementation plan](docs/PHASE-1-IMPLEMENTATION-PLAN.md)

## Phase 2 documentation

- [Design system and public experience](docs/PHASE-2-DESIGN-SYSTEM.md)
- [Benchmark research log](docs/PHASE-2-RESEARCH-LOG.md)
- [Accessibility and performance baseline](docs/PHASE-2-ACCESSIBILITY-PERFORMANCE.md)
- [Implementation log](docs/PHASE-2-IMPLEMENTATION-LOG.md)

## Phase 3 documentation

- [Identity and access architecture](docs/PHASE-3-IDENTITY-ACCESS-ARCHITECTURE.md)
- [Threat model](docs/PHASE-3-THREAT-MODEL.md)
- [Role and permission matrix](docs/PHASE-3-RBAC-MATRIX.md)
- [Verification state machines](docs/PHASE-3-VERIFICATION-STATE-MACHINES.md)
- [Research log](docs/PHASE-3-RESEARCH-LOG.md)
- [Implementation plan](docs/PHASE-3-IMPLEMENTATION-PLAN.md)
- [Architecture decisions](docs/PHASE-3-DECISIONS.md)
- [Implementation log](docs/PHASE-3-IMPLEMENTATION-LOG.md)

## Phase 4 documentation

- [Administration and operations plan](docs/PHASE-4-ADMIN-OPERATIONS-PLAN.md)
- [Admin operations charter](docs/PHASE-4-ADMIN-OPERATIONS-CHARTER.md)
- [Implementation plan](docs/PHASE-4-IMPLEMENTATION-PLAN.md)
- [Implementation log](docs/PHASE-4-IMPLEMENTATION-LOG.md)
- [Profile data dictionary and authorization matrix](docs/PHASE-4-DATA-DICTIONARY.md)
- [Companion profile and media workflow plan](docs/PHASE-4-COMPANION-PROFILE-PLAN.md)

## Ownership and third-party materials

All original work commissioned or created specifically for this project is intended to be owned by the project founder, subject to effective written assignments and applicable law. Third-party dependencies, media, fonts and other assets retain their respective licence terms. No inherited foundation-template material may be incorporated without documented rights. No project licence has been granted by this repository; absence of a licence does not remove GitHub platform permissions to view and fork public repositories.

Do not submit credentials, personal data, identity evidence, private media, production backups or other confidential material to this public repository.

## Technical direction

PHP-first modular monolith; MySQL/MariaDB; Apache/cPanel shared-hosting compatibility; one unified database with versioned migrations. No mandatory Node, Docker, Redis, AWS or VPS dependency. These are design constraints, not yet certified host capabilities.

## Development checks

Run `make verify` to lint PHP files and execute unit and integration tests. Use `make preflight` and the database CLI commands described in the operations guide. The production runtime has no Composer dependencies.

## Important release gates

The platform must enforce lawful adult-only scope, voluntary consent, companion autonomy, privacy and safeguarding. Jurisdiction-specific legal review and written payment-provider approval are required before enabling relevant services or payment methods. Public prices, rates, fees, deposits, checkout and payment instructions are prohibited by the product requirements.
