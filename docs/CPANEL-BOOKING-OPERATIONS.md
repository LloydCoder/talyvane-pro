# Phase 6 — cPanel Operations and Worker Runbook

This runbook describes how to operate the private booking workers on a cPanel shared-hosting deployment. It is not evidence that a production host has been configured or approved. Do not enable booking flags until legal, privacy, safeguarding, security and provider gates have been signed off.

## 1. Pre-deployment gates

1. Confirm the host permits PHP 8.5 or newer, PDO MySQL, Sodium, OpenSSL, Fileinfo and Argon2id.
2. Confirm MySQL 8.4/InnoDB, UTC server/session time, backups and restore procedures.
3. Keep `APP_DEBUG=false`, force HTTPS, and keep `BOOKING_WORKFLOWS_ENABLED=false` and `CONCIERGE_OPERATIONS_ENABLED=false` until all launch gates are approved.
4. Store `.env`, encryption keys, logs and private storage outside `public_html`. Do not put secrets in cron command text, Git, ticket comments or email.
5. Use a dedicated database account with only the runtime privileges required by the application. Run migrations through a separately controlled deployment account where the host permits it. The current repository uses `DB_USER` for runtime and CLI connections; separate migration credentials are a deployment hardening task and must not be assumed to exist.
6. Configure outbound mail, SPF, DKIM and DMARC; test delivery and bounce handling before enabling notifications.
7. Complete the privacy impact assessment, approved retention schedule, legal-hold procedure, safeguarding training and jurisdiction-specific review.

## 2. Required environment settings

Set values in the private environment file, not in the cron line:

- `BOOKING_WORKFLOWS_ENABLED=true` and `CONCIERGE_OPERATIONS_ENABLED=true` only after release approval.
- `BOOKING_ALLOWED_JURISDICTIONS` to the exact counsel-approved country codes. An empty value fails closed.
- `BOOKING_POLICY_VERSION` to the currently approved policy revision.
- `BOOKING_PAYLOAD_KEYRING` to comma-separated `version:base64-key` entries, each decoding to 32 bytes.
- `BOOKING_PAYLOAD_ACTIVE_KEY_VERSION` to a version present in the keyring.
- `BOOKING_PAYLOAD_FINGERPRINT_KEY` to a separate base64-encoded 32-byte secret. Keep this stable until all idempotency records using it have expired.
- `BOOKING_ALLOWED_ACTIVITY_CODES` empty until each activity code has an approved, activity-specific consent policy.
- `BOOKING_ACTIVITY_POLICY_VERSION` to the corresponding approved revision.
- `BOOKING_PRIVATE_RETENTION_DAYS` to the approved retention period, between 1 and 3650. Do not guess this value.
- `MAIL_FROM_ADDRESS` and `MAIL_FROM_NAME` to the verified sending identity.

Generate independent secrets using a cryptographically secure generator. Do not reuse `APP_KEY`, the payload encryption keys and the fingerprint key for one another. Preserve old payload encryption keys during rotation until every payload using them has been re-encrypted and backups/restore windows are accounted for.

## 3. Identify the correct PHP CLI binary

In cPanel, use MultiPHP Manager or the hosting provider's instructions to identify the CLI binary for the domain's PHP version. Do not assume `/usr/bin/php` or `/usr/local/bin/php`.

From Terminal or SSH, verify:

```sh
/path/to/php -v
/path/to/php -m
cd /home/ACCOUNT/private/talyvane-pro
/path/to/php bin/console app:check
/path/to/php bin/console db:check
/path/to/php bin/console db:migrate:status
```

The deployment path above is illustrative. Replace it with the actual private application path. Do not run migrations from a public document root.

## 4. Composer dependency and passkey deployment

Talyvane Pro now uses Composer for the maintained WebAuthn server library. Composer is a build/deployment-time tool; it is not required to run the application after the matching `vendor/` tree has been deployed.

1. Build on a controlled machine or CI runner using PHP 8.5+ and Composer 2. Use the exact repository commit and committed `composer.lock`; never run `composer update` against production.
2. From the private application root, run:

```sh
composer validate --strict --no-check-publish
composer install --no-dev --prefer-dist --no-interaction --no-progress --classmap-authoritative
composer check-platform-reqs --no-dev
composer audit --locked --no-interaction
```

3. Deploy the application code, `composer.json`, `composer.lock` and the matching `vendor/` directory as one release. Keep the application root, `vendor/`, `.env`, keys, logs and private storage outside the web document root. The domain document root must resolve only to the application's `public/` directory. Do not expose `vendor/` or the application root through a public alias.
4. Use the domain's actual PHP CLI binary to verify the deployed runtime and library autoloader:

```sh
/path/to/php -v
/path/to/php -m
/path/to/php -r 'require "/home/ACCOUNT/private/talyvane-pro/vendor/autoload.php"; if (!class_exists(\\Webauthn\\PublicKeyCredential::class)) { fwrite(STDERR, "WebAuthn dependency autoload failed\\n"); exit(1); }'
```

5. Confirm PHP 8.5+, `ext-json`, `ext-openssl`, PDO MySQL, Sodium, Fileinfo and Argon2id are available to the same PHP handler used by the domain. Run the application's preflight and database checks after deployment.
6. Keep `WEBAUTHN_ENABLED=false` until the exact HTTPS origin and RP ID are confirmed, the vendor tree is restored from backup, browser registration/assertion succeeds on the real domain, and session revocation/credential recovery are tested. A successful GitHub build does not certify a particular cPanel account.

Do not upload Composer credentials, `.env`, development dependencies or a vendor directory built from a different lockfile. If the host cannot provide PHP 8.5+ and the required extensions, do not enable passkeys or attempt to downgrade the package outside a separately reviewed compatibility change.

## 5. cPanel Cron schedule

After all gates are approved, create separate cron entries using the actual PHP binary and absolute application path. The schedule below is a starting point; tune it to host limits and observed queue volume.

```cron
* * * * * cd /home/ACCOUNT/private/talyvane-pro && /path/to/php bin/console booking:offers:expire >> /home/ACCOUNT/private/logs/booking-offers-expire.log 2>&1
* * * * * cd /home/ACCOUNT/private/talyvane-pro && /path/to/php bin/console booking:availability:expire >> /home/ACCOUNT/private/logs/booking-availability-expire.log 2>&1
* * * * * cd /home/ACCOUNT/private/talyvane-pro && /path/to/php bin/console booking:notifications:dispatch >> /home/ACCOUNT/private/logs/booking-notifications.log 2>&1
# Add only after PAYMENT_COORDINATION_ENABLED=true and all Phase 7 release gates are signed off:
* * * * * cd /home/ACCOUNT/private/talyvane-pro && /path/to/php bin/console payment:notifications:dispatch >> /home/ACCOUNT/private/logs/payment-notifications.log 2>&1
15 2 * * * cd /home/ACCOUNT/private/talyvane-pro && /path/to/php bin/console booking:privacy:retention >> /home/ACCOUNT/private/logs/booking-retention.log 2>&1
```

- Offer expiry and availability expiry are idempotent and bounded to 50 rows per invocation.
- Notification dispatch is bounded to 10 messages per invocation. It returns exit code 2 if the outbox has terminal `FAILED` records; monitor this as an alert condition.
- Retention is destructive and must not be scheduled until the approved retention schedule and legal-hold process are active. It purges eligible private booking payloads, not complete user accounts or all related personal data.
- `booking:payload:rotate` and `payment:payload:rotate` are controlled maintenance commands, not routine cron jobs. Run it only after adding the new key to the keyring and changing the active key version; retain old keys until the rotation is verified and backup-retention obligations are met.

The cron entries above are templates only. They have not been installed on a live cPanel account.

## 6. Logs, alerts and failure handling

- Keep logs outside the web root with owner-only permissions. Rotate logs and define a maximum size/retention policy.
- Configure cPanel cron email to a monitored operations mailbox, or use the host's supported alerting mechanism. Do not put private booking payloads, addresses, phone numbers, verification data or case details in log messages or alerts.
- Check the notification outbox counts for `PENDING`, `PROCESSING` and `FAILED`. Investigate terminal failures and expired leases; do not blindly reset or delete rows.
- Notification delivery is at-least-once. If the transport accepts a message but the database acknowledgement fails, a retry may deliver a duplicate. The current native PHP mail adapter has no provider idempotency contract.
- A stuck `PROCESSING` row should be investigated using its lease timestamp and claim token before recovery. Never manually edit the payload or expose recipient data in tickets.
- Restore drills must verify database, private storage, environment secrets and old payload keys together.

## 7. Privacy holds and erasure

Privacy holds are placed/released through the MFA-gated `/privacy/bookings/{booking_id}/hold` and `/release` endpoints by users with the `booking.privacy.manage` permission. Both actions append an audit event and a security event. A held booking payload is excluded from retention/erasure purges.

The retention worker clears only the encrypted private booking payload and key-version reference for eligible terminal bookings. It does not delete user accounts, identity verification records, immutable booking events, safeguarding records or unrelated personal data. A complete account-erasure workflow requires the separate privacy/retention phase, dependency review, legal-hold checks and a documented exception process.

## 8. Key rotation

1. Generate a new independent 32-byte payload encryption key.
2. Add it to `BOOKING_PAYLOAD_KEYRING` while retaining the old version.
3. Set `BOOKING_PAYLOAD_ACTIVE_KEY_VERSION` to the new version.
4. Keep `BOOKING_PAYLOAD_FINGERPRINT_KEY` unchanged.
5. Run `booking:payload:rotate` in bounded batches until no rows remain on old key versions.
6. Verify counts, error logs, backups and restore procedures.
7. Remove the old encryption key only after the approved backup and retention windows no longer require it.

Never rotate the fingerprint key while idempotency records that depend on it remain live.

## 9. Operational acceptance evidence

Before production activation, record the host, PHP binary/version, extensions, MySQL version, migration status, cron schedule, mail authentication results, backup/restore drill, retention approval, legal-hold test, key-rotation test, safeguarding reviewer coverage, alert recipient and sign-off owner. No production-readiness or legal-compliance claim should be made without this evidence.
