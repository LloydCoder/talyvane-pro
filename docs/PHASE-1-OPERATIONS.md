# Phase 1 Operations and Deployment

## Runtime
PHP 8.5 is the production baseline; PHP 8.6 is the forward-compatibility CI lane. Required extensions: PDO, PDO MySQL, OpenSSL and Fileinfo. Database: supported MySQL or MariaDB with InnoDB and utf8mb4. Apache needs mod_rewrite and permitted .htaccess overrides if the root fallback is used.

Preferred virtual-host document root is the repository public directory. Application source, configuration, migrations, logs and private storage remain outside it. The actual cPanel host is not certified yet: confirm PHP handler/version, extensions, database engine/version, Apache overrides, SSL termination and document-root settings in MultiPHP Manager before deployment.

## Configuration
Copy .env.example to .env outside public access. Generate an application key with php bin/console app:key:generate, then store it in APP_KEY in the private environment file. Use a separate high-entropy database password. Never commit .env. Process environment variables take precedence. The loader supports simple KEY=value entries only; it does not evaluate shell syntax or variable expansion.

The app:check preflight verifies PHP/extensions, APP_ENV, production debug mode, APP_KEY length, APP_URL HTTPS in production, database configuration and private writable storage.

## Commands
- make verify: PHP lint and unit/integration tests.
- make preflight: runtime, application configuration, extension and private-storage checks.
- make db-check: database connectivity without exposing credentials.
- make migrate-status: applied migration ledger.
- make migrate: apply pending versioned PHP migrations.

Run database commands from the application root. Back up the database and test restore before production migrations.

## Migration safety
Migrations use filenames YYYYMMDDHHMMSS_description.php and return the Migration interface. Checksums detect edits after application. The runner uses a MySQL named lock to prevent concurrent runners. MySQL DDL implicitly commits; DDL migrations must be forward-recoverable and report isTransactional=false. Only DML-only migrations may return true. Do not assume rollback undoes MySQL DDL. No business-domain tables are included in Phase 1.

## Logs and cPanel
Logs belong in private storage/logs. The logger redacts context keys associated with secrets and personal data, and only accepts event-code messages. Never log request bodies, identity evidence, payment details, credentials or raw session values.

Deployment checklist: set document root to public; select PHP 8.5 in MultiPHP Manager; confirm extensions; enable HTTPS; place .env outside public access; keep storage private and minimally writable; run app:check and db:check; test requests to app, config, database, storage, .env, README.md and vendor; verify headers and 404/405; test backup/restore; record host OS, PHP handler/patch, database version and test date.

If the host cannot set public as document root and does not honor the root .htaccess rules, do not deploy.
