# Original Source — Forensic Baseline

**Audit date:** 10 December 2026  
**Source repository:** https://github.com/awilliam8911/v-prive-website  
**Source production URL:** https://www.velorapriveag.com/  
**Source staging URL:** https://staging.velorapriveag.com/  
**Status:** Initial repository metadata and documentation inspection; owner asserts ownership of the customised deliverables built from a foundation template; source-code/runtime and chain-of-title verification remain incomplete.

## 1. Repository facts verified

- GitHub repository: `awilliam8911/v-prive-website`.
- GitHub repository owner: `awilliam8911`.
- Default branch: `main`.
- Repository metadata reports approximately 46 MB.
- Connected GitHub access for this audit has read/pull permission and no push permission.
- The latest commit observed during this inspection was `cec0c7711f5842d9954f5f352777e18af96278d4`, titled “Unify public page routes under PHP entry files (#21)”, dated 10 December 2026.
- The current root includes public routes, PHP endpoints, `admin/`, `assets/`, `database/`, `docs/`, `includes/`, `scripts/`, `tests/`, and `velora-private/`.
- The current `database/migrations/` directory contains 35 numbered SQL migration files (001–035).
- The current `tests/` directory contains 76 PHP test files.
- The README describes a PHP/vanilla JavaScript/MySQL/MariaDB application for Apache/cPanel. It recommends PHP 8.5+ and documents CI across PHP 8.3–8.6.
- The repository root has no `LICENSE` file at the time of inspection. This means no open-source reuse licence is declared in that repository; it does not negate the owner's separate claim to commissioned/customised deliverables. The foundation template and developer assignment must be assessed separately.

## 2. Current documented capabilities

The source README and audit documents describe:
- Public homepage, service, profile, destination, booking/enquiry, membership, FAQ, contact, editorial and legal pages.
- PHP public endpoints and a MySQL/MariaDB administration system.
- Super Admin authentication, roles/permissions, session controls, MFA and selected two-person approvals.
- Profile, service, location, membership, enquiry, media and content management.
- CMS/page builder, themes, header/footer management, translation workflows and scheduled publishing.
- Booking CRM/calendar, resource capacity, reminders and outbound webhook delivery.
- Private media quarantine/storage, scan evidence, optional ClamAV integration and member-specific grants.
- Privacy request intake/export, retention controls for selected datasets, safeguarding evidence expiry and withdrawal/takedown workflows.
- Encrypted backup/restore runners and optional S3-compatible replication.
- SEO metadata, sitemap and internal crawl diagnostics.
- Automated PHP/JavaScript regression tests and project data validation.

These are **documented source capabilities**, not independent proof that each workflow works in a live hosting environment.

## 3. Evidence and documentation drift

The repository contains historical audit documents and later changes. The current README and current migration directory refer to migrations 001–035, while some audit snapshots still report 29 migrations and an earlier file count. Migration 035 adds business identity management. Therefore:
- Treat the current `main` tree as the source snapshot to inspect.
- Treat audit documents as dated evidence, not current truth by default.
- Reconcile each claimed feature to current source, test coverage and live acceptance.
- Do not reuse old counts or statements without checking the current tree.

The original audit documents themselves explicitly state that source-level checks and green CI do not prove HostSailor deployment acceptance, database transactions, mail delivery, browser behavior, accessibility, performance, backup restoration or penetration-test completion.

## 4. Live environment access

During this inspection, the web access environment could not open either the supplied staging or production URL. This is an inspection limitation. It does not establish that the sites are offline. The original repository's historical baseline also records that direct access was unavailable during its earlier inspection.

Required follow-up:
- Obtain authorised staging access and a test account, if available.
- Capture desktop and mobile screenshots of public and authenticated flows.
- Record HTTP status, redirects, console/network errors and form behavior.
- Do not probe production destructively or use real customer/companion data.
- Do not access private admin areas without explicit authorisation.

## 5. Key architecture observations

The current source is no longer accurately described as only a static HTML site with a small PHP layer. Its later source and docs describe a hybrid that includes static/PHP public routes, a PHP backend, PDO/MySQL administration and workflows, versioned SQL migrations, static legacy assets and database-backed content modules.

The source's own architecture documentation notes remaining hybrid/legacy areas and unfinished integrations. Talyvane Pro must not inherit the source architecture by assumption. We will design a fresh modular monolith with:
- Native PHP and PDO.
- MySQL/MariaDB as the single source of truth for business data.
- One consolidated `database.sql` generated from versioned migrations.
- A controlled public presentation layer and permission-gated portals.
- Private storage outside the public document root where the host permits.
- cPanel-compatible installation, upgrade, backup and recovery.

## 6. Known conflicts with the new product brief

Historical source documentation includes requirements to preserve five payment methods and a specific published address. Those are source-project decisions and are **not** adopted as Talyvane Pro requirements.

The current Talyvane Pro requirements instead specify:
- No public prices or numeric commercial terms.
- No public checkout or public payment links.
- Candidate payment methods (digital wallets/cryptocurrency, eligible cards, bank transfer, Zelle where available, verified PayPal) are displayable only after jurisdictional and provider approval.
- No public address unless the legal operator confirms that publication is required and safe.
- Official payment marks only, subject to provider brand rules and confirmed acceptance.
- Private payment instructions only through authorised, verified business communication channels.

## 7. Owner's ownership clarification

On 10 December 2026, the project owner explicitly clarified that they own the customised V-Prive implementation, including all images, profiles, content, location data, backend, Super Admin, PHP files and database, and that their developer built these customised components from the foundation template. This is an owner-provided declaration and updates the working provenance position.

The audit must now distinguish: (a) the underlying foundation template, reportedly associated with Scent; (b) developer-authored commissioned modifications; (c) owner-provided or owner-commissioned content and assets; and (d) third-party libraries, media, likenesses and personal data. The lack of a root repository LICENSE is not proof that the owner lacks rights in their commissioned modifications. Conversely, the owner's claim to customised deliverables does not by itself prove that the foundation template or third-party material can be redistributed or white-labelled.

## 8. Forensic work still required

- [ ] Enumerate every current source file and classify by origin, function and sensitivity.
- [ ] Inspect all commit history, pull requests, contributors and relevant branches.
- [ ] Identify the exact foundation template, supplier/author, purchase/commission date and licence/contract.
- [ ] Obtain/review the developer agreement, invoices and written IP assignment or applicable ownership terms.
- [ ] Compare initial foundation against later commits to identify template-origin files and developer/owner contributions.
- [ ] Inspect source notices, copyright headers and third-party licences; no root LICENSE was found.
- [ ] Inventory images, fonts, icons, video, copy, themes and design assets; verify licences, releases and permitted uses.
- [ ] Inspect `database/database.sql`, migrations, schema, seed data and import scripts for source data, personal data and owner-created customisations.
- [ ] Inspect dependency manifests and embedded/vendor code.
- [ ] Run secret scanning and review Git history for exposed credentials; never reproduce any secret found.
- [ ] Review source tests and CI; independently reproduce only in a controlled environment.
- [ ] Verify staging deployment with authorised access.
- [ ] Produce a file-level reuse/exclusion decision.

## 9. Initial conclusion

The original repository is a mature and actively modified platform, not merely a starter template. The project owner asserts ownership of the customised deliverables and wants them considered for reuse. Talyvane Pro can therefore evaluate those deliverables through a file-level provenance audit rather than treating all custom work as excluded. The foundation template, third-party material, original brand/trade dress, likeness rights and personal-data permissions remain separate clearance questions. No blanket source redistribution or white-label right is inferred from the owner declaration alone.
