# Render Free and Supabase deployment

This guide deploys the existing Laravel UBMS application from GitHub to a Render Free Docker web service, with Supabase PostgreSQL and private Supabase Storage. It keeps local development on SQLite and local storage.

Render Free is intended for demos and hobby projects, not production availability: web services sleep after 15 minutes without inbound traffic, take about a minute to wake, and lose local filesystem changes. Supabase Free projects may pause after inactivity and do not provide downloadable database backups. Keep an independent backup of business data.

## What this deployment preserves

The database import preserves existing IDs, password hashes, roles, permissions, relationships, and business records. The existing app features remain in place:

- Permission-based authentication, user administration, roles, permissions, login history, activity records, dashboard metrics, and sales/stock forecasts.
- Product catalog, categories, brands, pricing, stock balances, stock movements, and product photos.
- Point-of-sale sales, payments, receipts, VAT calculations, and transactional stock deductions.
- Suppliers, purchase orders, partial/final receiving, inventory updates, and purchase prices.
- Customers, repair jobs, technician assignments, parts usage, job billing, and payment receipts.
- Employee profiles, organization structure, schedules, attendance, leave approvals/balances, holidays, payroll, deductions, employer contributions, and cash advances.
- Sales reports and company/receipt settings.

The current verified SQLite snapshot contains 56 tables and 262 rows. It passed SQLite integrity and foreign-key checks. The audited `storage/app` tree contained no uploaded files, and no product image paths were populated, so there are no existing images to transfer from that snapshot.

## Files prepared for Render/Supabase

- `Dockerfile.render` builds Vite assets and a PHP 8.3 Apache image with PostgreSQL support.
- `docker/render-entrypoint.sh` validates production configuration, binds Apache to Render's `PORT`, and runs only pending Laravel migrations.
- `render.yaml` defines the Free Docker web service, `/up` health check, and environment-variable prompts.
- `config/database.php`, `config/filesystems.php`, and `.env.example` configure PostgreSQL SSL and local/private-S3 product image disks.
- The product image upload/display/delete paths now use the selected disk; Supabase image display uses a 10-minute temporary URL.
- `database/supabase/secure-public-schema.sql` disables client-role access to UBMS tables in the exposed `public` schema.
- `app/Services/Database/SqliteToPostgresImporter.php` keeps its empty-target/transaction checks and additionally validates deferred and unvalidated PostgreSQL foreign keys.
- `.gitignore` and `.dockerignore` already exclude `.env`, SQLite files, backups, logs, local uploads, `vendor`, `node_modules`, and built assets. Dependency lockfiles and migrations remain included.

No Supabase or Render resource was created or changed by preparing these files. No push or deployment was performed.

## 1. Create Supabase resources

1. Create a dedicated Supabase project for UBMS. Do not reuse a project whose `public` schema contains another application's tables; the hardening SQL below applies to tables in that schema.
2. In **Connect**, select the **Session pooler** connection (IPv4-compatible), not the transaction pooler. Use the pooler hostname, port `5432`, database `postgres`, and the username shown by Supabase (commonly `postgres.<project-ref>`). Require SSL.
3. In Supabase Storage settings, enable the S3 protocol. Create a **private** bucket, for example `ubms-uploads`. Create S3 credentials and copy the S3 endpoint and region shown by Supabase.
4. Treat the S3 access key and secret as server-only credentials. Supabase documents that S3 access keys have broad access across buckets and bypass Storage RLS. Do not put them in Vite variables, browser code, GitHub source, or chat. Do not use a Supabase `service_role`/secret API key for this Laravel filesystem.
5. Before exposing the app, run `database/supabase/secure-public-schema.sql` in the Supabase SQL Editor as the project database owner. It enables RLS and revokes `anon`/`authenticated` table and sequence privileges in `public`; it creates no policies because UBMS uses Laravel's direct PostgreSQL connection, not Supabase's Data API. Laravel's existing authentication and permission middleware remain the application authorization boundary. Run this only in the dedicated UBMS project. Re-run it after adding public-schema tables; default privileges are also revoked for objects created by the role that runs the script.

## 2. Back up and import the SQLite database

Do not upload the SQLite database to GitHub or the Docker image. Stop the local app, queue workers, and other writers before taking a fresh copy. Keep the original database unchanged.

The verified local backup made during preparation is outside OneDrive and the repository:

```text
%LOCALAPPDATA%\UBMS\backups\render-supabase-before-migration-<timestamp>\database.sqlite
```

Its SHA-256, integrity result, row count, and table count are reported in the completion summary. The backup directory ACL is restricted to the current Windows user and `SYSTEM`.

Install/enable the `pdo_pgsql` PHP extension in the CLI `php.ini` used by Composer and Artisan. Then, from PowerShell, set the Supabase connection values as process-only variables (never add them to `.env.example` or commit them):

```powershell
$env:DB_CONNECTION = 'pgsql'
$env:DB_HOST = Read-Host 'Supabase session pooler host'
$env:DB_PORT = '5432'
$env:DB_DATABASE = 'postgres'
$env:DB_USERNAME = Read-Host 'Supabase session pooler username'
$securePassword = Read-Host 'Supabase database password' -AsSecureString
$passwordPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePassword)
try {
    $env:DB_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($passwordPointer)
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($passwordPointer)
}
$env:DB_SSLMODE = 'require'
```

From the project root, create the target schema and then run the guarded import against the verified backup:

```powershell
php artisan config:clear
php artisan migrate --force
$backup = Join-Path $env:LOCALAPPDATA 'UBMS\backups\render-supabase-before-migration-<timestamp>\database.sqlite'
php artisan ubms:import-sqlite-to-postgres $backup --dry-run
php artisan ubms:import-sqlite-to-postgres $backup --force
```

Proceed to `--force` only if the dry run confirms matching table names, columns, foreign keys, and migration history, and confirms that every non-migration target table is empty. The importer refuses a non-empty target, wraps the copy in a transaction, preserves explicit IDs, checks row counts and PostgreSQL foreign keys, and resets sequences. A successful import is one-time; do not run it again against the populated database. It never uses `migrate:fresh`, `db:wipe`, or a destructive replacement.

Clear process-only connection variables when finished:

```powershell
Remove-Item Env:DB_CONNECTION,Env:DB_HOST,Env:DB_PORT,Env:DB_DATABASE,Env:DB_USERNAME,Env:DB_PASSWORD,Env:DB_SSLMODE -ErrorAction SilentlyContinue
```

The app's database-backed sessions, cache, jobs, and failed-jobs tables are part of the migrations. No application jobs are currently dispatched, so a separate queue worker is not needed. Existing user accounts and password hashes are imported; do not reseed or regenerate the APP_KEY.

### Transfer uploaded files, if any

The verified snapshot contains no uploaded product images. If you have files from another local copy, preserve the existing object keys (for example `products/photo.png`) so database `image_path` values continue to work. Use an S3-compatible client and the endpoint/region/credentials from Supabase to copy the contents of `storage/app/public` into the private bucket. Use a copy/sync command without a delete option, then check the object list and sample downloads before deploying. Keep a separate local copy because Supabase S3 currently does not provide normal S3 versioning semantics.

## 3. Configure Render

1. Push the `panel-revisions` branch to the GitHub repository configured for Render when you are ready. This branch contains the latest complete application revisions and includes the Render/Supabase deployment files. The push is intentionally not performed as part of this audit. Ensure `origin` points to the intended repository before pushing:

   ```powershell
   git push -u origin panel-revisions
   ```

2. In Render, create a **Blueprint** from the repository and select the `panel-revisions` branch. Review `render.yaml`; it creates one Free Docker web service using `Dockerfile.render`, and configures `/up` as its health check.
3. Enter the variables marked as secrets/prompts in the Blueprint. Use the **Supabase session pooler** details, not a local database or the transaction pooler. Do not set `DB_URL`; the entrypoint intentionally requires the separate `DB_*` fields and `DB_SSLMODE=require`.
4. Set `APP_URL` to the Render HTTPS URL if it is not already provided by the service; the entrypoint otherwise uses Render's `RENDER_EXTERNAL_URL`. Render supplies `PORT`; do not hardcode it.
5. Deploy only after the Supabase schema, import, and private bucket are ready. Startup applies only pending migrations with `php artisan migrate --force`; it does not run database seeders. An empty database therefore needs the approved initial-data setup before users can sign in. Do not seed an already populated database without reviewing the seeder effects, and do not expose the service while the import target is waiting for its initial data copy.
6. Confirm the `/up` health check passes, then sign in using an existing imported account and test role-based access, inventory, and product image upload/display/delete.

### Exact Render environment variables

| Variable | Value |
| --- | --- |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | Copy the existing local key securely from `.env`; do not generate a new key on deploy. |
| `APP_URL` | Render's public HTTPS URL; may be omitted if `RENDER_EXTERNAL_URL` is available. |
| `LOG_CHANNEL` | `stderr` |
| `DB_CONNECTION` | `pgsql` |
| `DB_HOST` | Supabase **Session pooler** host |
| `DB_PORT` | `5432` |
| `DB_DATABASE` | `postgres` |
| `DB_USERNAME` | Supabase pooler username shown in its connection details |
| `DB_PASSWORD` | Supabase database password; secret |
| `DB_SSLMODE` | `require` |
| `SESSION_DRIVER` | `database` |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_HTTP_ONLY` | `true` |
| `SESSION_SAME_SITE` | `lax` |
| `CACHE_STORE` | `database` |
| `QUEUE_CONNECTION` | `database` |
| `FILESYSTEM_DISK` | `local` (general application disk; product images use the separate disk below) |
| `PRODUCT_IMAGE_DISK` | `supabase` |
| `EMPLOYEE_DOCUMENT_DISK` | `supabase` |
| `SERVICE_ATTACHMENT_DISK` | `supabase` |
| `AWS_ACCESS_KEY_ID` | Supabase S3 access key; secret |
| `AWS_SECRET_ACCESS_KEY` | Supabase S3 secret key; secret |
| `AWS_DEFAULT_REGION` | Region shown in Supabase S3 settings |
| `AWS_BUCKET` | Private bucket name, such as `ubms-uploads` |
| `AWS_ENDPOINT` | S3 endpoint shown by Supabase, typically `https://<project-ref>.storage.supabase.co/storage/v1/s3` |
| `AWS_USE_PATH_STYLE_ENDPOINT` | `true` |
| `RUN_MIGRATIONS` | `true` |
| `MAIL_MAILER` | `smtp` |
| `MAIL_SCHEME` | SMTP provider scheme, commonly `smtp` |
| `MAIL_HOST` | SMTP provider host; secret/provider-specific configuration |
| `MAIL_PORT` | SMTP provider port, commonly `587` |
| `MAIL_USERNAME` | SMTP username; secret |
| `MAIL_PASSWORD` | SMTP password; secret |
| `MAIL_FROM_ADDRESS` | Verified sender address |
| `MAIL_FROM_NAME` | `UBMS` |

Do not set `PORT` manually. Configure a real SMTP provider in Render before relying on password-reset emails. Production defaults to SMTP, and the failover configuration does not log mail, so delivery failures do not expose password-reset links in application logs.

## 4. GitHub upload and redeploy

The repository rules already exclude `.env`, database files, backups, logs, local uploads, `vendor`, `node_modules`, and generated Vite output. Include source code, `composer.json`/`composer.lock`, `package.json`/`package-lock.json`, migrations, Docker files, `render.yaml`, and this guide.

After reviewing the staged diff and confirming it contains no secrets:

```powershell
git status --short
git add render.yaml RENDER_SUPABASE_DEPLOYMENT.md
git diff --cached --stat
git commit -m "Point Render deployment to latest system branch"
git push -u origin panel-revisions
```

Render can auto-deploy later commits on the configured branch. For an existing Render service, review its environment variables before redeploying; never run destructive database commands to fix a failed deployment.

## Troubleshooting

- **Render returns 502 / container exits:** inspect Render logs for the first entrypoint error. Check `APP_KEY`, the HTTPS `APP_URL`, numeric `PORT`, PostgreSQL pooler host/user/password, `DB_SSLMODE=require`, and the required S3 settings. Secrets must be entered in Render, not in Git.
- **Database connection timeout or TLS failure:** use Supabase's IPv4-compatible Session pooler on port `5432`; verify pooler username format and `DB_SSLMODE=require`. Do not switch to the transaction pooler for the importer.
- **Import refuses the target:** this is a safety guard. Confirm the target belongs to the dedicated UBMS project, has the matching Laravel migrations/schema, and that no application or user has written to its tables. Do not truncate tables or rerun migrations destructively.
- **Import schema/FK mismatch:** stop and investigate the source backup and target migration history. Preserve both databases and make a new verified backup before attempting a corrected migration.
- **Product images return 403/404:** verify the bucket is private, S3 protocol is enabled, endpoint/region/key/bucket values match Supabase settings, `PRODUCT_IMAGE_DISK=supabase`, and the database `image_path` matches the object key. Temporary image URLs expire after 10 minutes.
- **Password reset is not delivered:** configure SMTP; the default `log` mailer does not send email.
- **Missing CSS/JavaScript:** confirm Render built the Dockerfile and `npm run build` completed. The image copies Vite's `public/build` output from the Node build stage.
- **Free service is asleep or Supabase is paused:** the first request can be slow; check the Render and Supabase dashboards and free-tier usage/paused-project notices.

## Verification limits

The local PHPUnit suite and Vite production build can be run in this workspace. The machine has no Docker CLI or local PostgreSQL server, so a container build and live Supabase migration/import cannot be verified here. Do not use a real populated Supabase database as a test target.
