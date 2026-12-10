# Architecture and Data Baseline

## Direction
PHP-first modular monolith on Apache/cPanel shared hosting, using MySQL or MariaDB. No mandatory cloud, Node build, Docker, Redis or external queue. Optional integrations must degrade safely and be replaceable.

## PHP support policy
As of 10 December 2026, PHP 8.6 is a stable supported branch, and PHP 8.5 is actively supported. cPanel's EasyApache 4 availability varies by operating system; cPanel's published support table currently lists PHP 8.5 as available/supported on several modern OS families but not all. Therefore:
- Primary compatibility baseline: PHP 8.5, because it is a current actively supported branch and is available in common current cPanel environments.
- Forward-compatibility CI lane: PHP 8.6 after all tests and dependencies support it.
- PHP 8.4 may be a temporary compatibility lane for hosts, but its active-support period ends 31 December 2026; it must not become the long-term production baseline.
- Installer must detect PHP version and required extensions and fail clearly when unsupported.
- Before selecting a host, verify the exact cPanel OS, PHP-FPM/handler, extensions, MySQL/MariaDB version, document-root control, cron and outbound mail. Never rely on a generic cPanel capability statement as proof about a specific account.

Official sources:
- PHP supported versions: https://www.php.net/supported-versions.php
- cPanel PHP availability: https://support.cpanel.net/hc/en-us/articles/4412144152855-What-versions-of-PHP-does-cPanel-support

## Domain boundaries
Core/configuration; Identity/access; Companions; Clients; Agencies/staff; Discovery; Services; Enquiries/bookings; Concierge; Membership; Payments/commercial; Jurisdiction/legal; Verification; Media rights; Safeguarding; Privacy; CMS/content; Themes; Notifications; Analytics; Security/audit; Operations/install/upgrade.

Modules use one canonical database, shared authorization and transaction boundaries. Avoid duplicate identity stores and cross-module direct SQL coupling.

## Unified database
One MySQL/MariaDB database per installation. Versioned migrations are the source of truth. The consolidated fresh-install SQL is deterministically generated from approved migrations and safe seed data. Do not maintain a competing hand-edited schema.

Fresh install creates schema, indexes, foreign keys, essential settings and non-sensitive demo data. Upgrade runner applies migrations in order, verifies checksums, preserves data and provides preflight/backup/rollback guidance. Destructive migrations require explicit approval and recovery plan.

## Proposed domain tables
Identity: users, roles, permissions, user_roles, role_permissions, sessions, mfa_methods, recovery_codes.
Companions/clients: companions, companion_profiles, companion_locations, companion_availability, companion_consents, clients, agencies, agency_staff, agency_assignments.
Services: service_categories, service_translations, service_media, companion_service_categories, service_jurisdiction_rules.
Bookings: enquiries, enquiry_events, booking_records, booking_events, cancellations, disputes.
Media/verification: media_assets, media_permissions, media_derivatives, media_withdrawals, media_access_logs, verification_cases, verification_evidence, verification_events.
Legal/safety: jurisdictions, jurisdiction_rules, legal_approvals, legal_review_events, safety_reports, incident_cases, escalations, case_access_logs.
Privacy/commercial: privacy_requests, retention_policies, processing_records, data_breaches, private_quotations, payment_provider_approvals, payment_records, refund_records, financial_audit_logs.
Platform: content_pages, content_versions, translations, themes, theme_versions, navigation_items, notifications, delivery_attempts, audit_events, security_events, approval_requests, access_reviews, analytics_events, aggregated_metrics, system_health_events, backup_records, deployment_history, schema_migrations.

Names are conceptual; normalize after ERD and data dictionary. Do not store raw card data/CVV, plaintext passwords or restricted evidence in general-purpose tables.

## Data classification
Public: approved copy, published profile fields and coarse location.
Internal: staff workflow status.
Confidential: client contact, enquiries, communications, private quotations.
Restricted: ID evidence, age verification, biometric outputs, exact location, safety incidents, payment identifiers, credentials and legal case material.

Restricted data requires least-privilege access, separate storage/keys where feasible, purpose limitation, access logging, short documented retention and secure deletion. Never copy into analytics, ordinary logs, email or public URLs.

## Integrity/security
InnoDB, foreign keys, unique constraints, UTC timestamps, prepared statements and explicit transactions. Critical state transitions use append-only event records. Idempotency for imports, webhooks and notifications. Multi-tenancy is a later decision requiring isolation design; do not casually add tenant_id. Backup encryption, offsite copy and restore rehearsal required.

## Media
Private storage outside document root where possible; otherwise deny-by-default server rules and PHP authorization gateway. Random names, content inspection, image re-encoding, metadata stripping, size limits, malware scan/quarantine and access logs. Never trust extension or client filename. Public renditions only from approved source assets.

## cPanel constraints
Installer checks PHP branch/extensions, PDO MySQL, fileinfo, image support, writable private storage, HTTPS, rewrite, DB privileges, mail and cron. Long-running jobs must be bounded and resumable. No shell access required; CLI is optional acceleration.

## Required artifacts before implementation
ERD, data dictionary, module dependency map, route/API inventory, state machines, RBAC matrix, data-flow diagram, retention schedule, migration strategy, backup/restore runbook, cPanel support matrix and deployment threat model.
