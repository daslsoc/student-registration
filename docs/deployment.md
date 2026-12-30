# Deployment (shared server)

Production runs on a **shared server, not Docker**. Deploys happen by uploading
the project files on top of the existing install. That changes the risks: there
are **no long-running processes**, and **uploaded files are live immediately**.
Work through this list in order.

> Docker (`docker-compose.yml`, the `Makefile`) is **dev-only**. None of it
> runs in production.

## Before the first deploy

1. **PHP version.** Confirm the host runs **PHP >= 8.4** (composer.json
   requires it). If it's older, you cannot deploy — get it upgraded first.
   On DreamHost set the domain to PHP 8.4 in the panel, and on the shell use
   `php-8.4` (plain `php` is 8.2): wherever this guide says `php artisan`,
   run `php-8.4 artisan`, including in crontab.
2. **Document root = `public/`.** Point the domain/subdomain docroot at the
   project's `public/` directory. If the server serves the project root
   instead, your `.env` and source become web-readable. (On cPanel-style hosts
   without a configurable docroot, use the standard "move public to web root +
   adjust paths" approach.)
3. **Production `.env` (lives on the server — never overwrite it on deploy):**
   - `APP_ENV=production`, `APP_DEBUG=false`
   - a real `APP_KEY` (`php artisan key:generate` once)
   - `SESSION_SECURE_COOKIE=true` (and HTTPS enabled/forced)
   - real MySQL creds + DB name
   - `MAIL_*` for the real mailer
   - **live** `STRIPE_SECRET`
   - all `custom.*` vars (school name, emails, pricing, WhatsApp URL, GA id) —
     see `config/custom.php`
   - `QUEUE_CONNECTION` — see step 6.

## What to upload (and what NOT to)

4. **Never upload `bootstrap/cache/*.php`.** A stale `config.php` overrides
   `.env` entirely and can pin the wrong (even production) database — this is
   the single most dangerous file to ship. Exclude `bootstrap/cache/` from the
   upload, or delete those files on the server after uploading.
5. **Build and upload front-end assets.** `public/build/` is gitignored and the
   server has no Node. Build locally and upload the result:
   ```bash
   npm ci && npm run build      # produces public/build/ (manifest + assets)
   ```
   Without it, `@vite(...)` throws "Unable to locate file in Vite manifest".
   Also upload `vendor/` (run `composer install --no-dev --optimize-autoloader`
   locally) unless the host has Composer + SSH.

## Email / queue (important — easy to miss)

6. **Emails are queued.** The confirmation / update-link / WhatsApp mailables
   are `ShouldQueue`, so they only send when something processes the queue.
   With no worker daemon on shared hosting, pick one:
   - **Simplest:** set `QUEUE_CONNECTION=sync` — mail sends inline during the
     request (slightly slower responses, no worker needed).
   - **Or:** keep a queued driver and add a cron job:
     ```
     * * * * * cd /path/to/app && php artisan queue:work --stop-when-empty >> /dev/null 2>&1
     ```
   Without one of these, **registrations succeed but no emails are ever sent.**

## Every deploy

Do these in order (OPS-67). `php-8.4` is DreamHost's PHP 8.4 binary; plain `php` is 8.2.

7. **Go to maintenance mode first if `vendor/` or the migrations change:**
   ```bash
   php-8.4 artisan down --retry=60
   ```
   Upload a new `vendor/` as **`vendor.new/`** and swap it in, never on top of
   the running one:
   ```bash
   mv vendor vendor.old && mv vendor.new vendor
   # check the site, then: rm -rf vendor.old
   ```
   On 29 Dec 2026 uploading library files on top of a running site gave a few
   seconds of PHP fatal errors (half-copied files) on two of these apps.
8. **Upload the code and `public/build/`** (built locally with
   `npm ci && npm run build`). **Never upload `bootstrap/cache/*.php` or `.env`.**
9. **Rebuild the caches, then bring the site back:**
   ```bash
   php-8.4 artisan optimize:clear
   php-8.4 artisan migrate --force
   php-8.4 artisan optimize     # caches config, events, routes and views
   php-8.4 artisan up
   ```
10. **After ANY later `.env` change run `php-8.4 artisan optimize` again.**
    Config is cached, so `.env` edits are otherwise ignored.
11. **OPcache: keep DreamHost's default `validate_timestamps=On`** (files are
    rechecked every 2 s). An upload-on-top deploy can't restart PHP, so turning
    it off would keep the old code running. Decision recorded (OPS-67).
12. **Fix writable paths** if uploading reset them:
    ```bash
    chmod -R 775 storage bootstrap/cache
    ```
13. **Storage symlink** (only if you serve user uploads): `php-8.4 artisan storage:link`.

## After deploy — smoke test

- Load the home page and `/registration` over **HTTPS** (no 500s).
- Submit a test registration end-to-end through Stripe **test mode** and
  confirm: payment recorded, status `completed`, and the confirmation email
  arrives (proves the queue path works).
- Check the log isn't filling with errors: `storage/logs/laravel.log`.

## Backups

Before running any of the destructive queries in
[operations.md](operations.md) (e.g. the annual `registration_status` reset),
**take a database backup**. Keep a regular automated backup of the prod DB.

## Related

- [operations.md](operations.md) — admin SQL/PHP snippets and the annual reset.
- [security.md](security.md) — security review, fixes, and follow-ups
  (notably: add a Stripe **webhook** so payment confirmation doesn't depend on
  the browser redirect).
