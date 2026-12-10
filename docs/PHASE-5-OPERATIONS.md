# Phase 5 — Operations and Activation

## Default-safe configuration

Keep both flags disabled in production until all external launch approvals are documented:

```dotenv
PUBLIC_DISCOVERY_ENABLED=false
PUBLIC_DISCOVERY_INDEXING_ENABLED=false
```

Indexing is effective only when discovery is enabled. Set `APP_URL` to the canonical HTTPS origin; canonical URLs are never derived from request headers. Public discovery requires the configured `APP_KEY`, a working MySQL/MariaDB connection, the Phase 4 and Phase 5 migrations, and the private media root.

## Migration and storage

1. Back up the database and private media storage.
2. Apply reviewed migrations with `php bin/console db:migrate`.
3. Verify migration status and database connectivity.
4. Keep `PRIVATE_MEDIA_STORAGE_PATH` outside the public document root and restrict filesystem permissions to the PHP worker.
5. Confirm approved public JPEG renditions are present and that the PHP worker can read them.
6. Keep shared CDN/browser caching disabled for public media; delivery uses `private, no-store` because rights and verification are rechecked per request.

The Phase 5 migration creates `public_discovery_rate_limits`. It stores HMAC-derived address buckets, not raw client IPs. Stale buckets are removed after one day during periodic request cleanup. Apply upstream edge rate limits as an additional defence; do not trust client-supplied forwarding headers unless a trusted proxy chain is explicitly configured.

## Activation gates

Do not enable discovery or indexing until jurisdiction/legal review, privacy impact assessment, safeguarding approval, age/identity provider readiness, media-rights review, content moderation operations, mail/TLS, host compatibility, backup/restore and incident-response procedures are signed off. Public prices, payment instructions, checkout, bookings and availability promises remain out of scope.

## Rollback

Set both flags to false immediately to hide discovery and disable indexing. This does not revoke already downloaded copies; media rights revocation must be recorded in Phase 4 and delivery will fail closed on subsequent requests. Retain rate-limit data only as long as operationally necessary.
