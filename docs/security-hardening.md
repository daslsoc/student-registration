# School student registration — Security hardening tracker

**System:** `student-registration` · **Tier:** App · ASVS L2 · **Repo:** `daslsoc/student-registration` · **URL:** https://student-registration.slbvc.org
**Created:** 2026-12-30 from `estate/templates/laravel-hardening.md` (template v1)
**Last reviewed:** 2026-12-30

This is the app's hardening tracker. It has three parts:

1. **Baseline controls.** These are the same for every app in the estate. Their status lives in
   `estate/security/SCORECARD.md` and is checked nightly or recorded in `estate/security/manual.toml`.
   Don't delete them. If one doesn't apply, record it as `na` with a reason in `manual.toml`.
2. **Common Laravel items.** These come from the template and are tracked here. Delete any that
   don't apply (and say why under *Decisions*). Add evidence and dates as you go.
3. **Project-specific items.** Add your own with IDs `P-01`, `P-02` and so on.

Severity: 🔴 critical · 🟠 high · 🟡 medium · 🔵 low. Status: ❓ not reviewed · ❌ open ·
🟡 partial · ✅ done (date + commit) · ➖ not applicable (say why).
`L2` items are required for apps holding sensitive personal data (tier `app-l2`) and recommended otherwise.

**Generic guidance:** `best-practice/software-development/web-development/php-laravel-mysql-security.md`
(the *Guide* refs below point at its sections).

---

## 1. Baseline controls (status → scorecard)

Snapshot taken 2026-12-30. The scorecard is authoritative; re-run `estate/bin/scorecard.py --only student-registration`.

| Control | Status | Note |
|---|---|---|
| **GH-01** Dependabot alerts enabled | ✅ |  |
| **GH-02** Dependabot security updates enabled | ✅ |  |
| **GH-03** Secret scanning + push protection (public repos; private needs paid GHAS) | ✅ |  |
| **GH-04** Merged branches auto-deleted | ✅ |  |
| **GH-05** Owner account/org requires 2FA | ✅ | org-enforced |
| **GH-06** No secrets in git history (gitleaks) | ✅ | scanned 2026-12-27 |
| **GH-07** No .env or private key files tracked | ✅ |  |
| **SC-01** CI runs tests on every pull request | ✅ | tests.yml |
| **SC-02** Dependency audit in CI (composer/npm/pip audit) | ✅ |  |
| **SC-03** dependabot.yml covers every ecosystem + github-actions | ✅ |  |
| **SC-04** Dependabot PRs auto-merge only when CI passes | ✅ |  |
| **SC-05** Dependabot cooldown (don't auto-merge day-0 releases) | ✅ |  |
| **SC-06** Lockfiles committed | ✅ |  |
| **SC-07** CI green on the default branch | ❌ | Tests: failure 2026-12-22 |
| **SC-08** Scanned by local SonarQube | ✅ |  |
| **SC-09** No front-end libraries from CDNs in views (Dependabot can't see them); floating versions fail | ✅ | fixed on branch security/ops-12-hardening (checked with the scorecard's own grep); confirm with the scorecard after merge |
| **NET-01** HTTP redirects to HTTPS | ✅ | 301 → https |
| **NET-02** HSTS header | ✅ | max-age=31536000 |
| **NET-03** Security headers (nosniff, frame-ancestors/X-Frame-Options, Referrer-Policy) | ✅ |  |
| **NET-04** Content-Security-Policy enforced (report-only = partial) | ❌ | missing |
| **NET-05** No debug pages or version leaks (X-Powered-By, Whoops, stack traces) | ✅ |  |
| **NET-06** Uptime-probed by the monitoring platform | ✅ |  |
| **NET-07** Backed up nightly (local + NAS) and last run OK | ✅ |  |
| **APP-01** Supported framework + runtime (Laravel 13, PHP ≥ 8.3) | ✅ | Laravel 13.48, PHP ^8.4 |
| **APP-02** Session cookies Secure + HttpOnly + SameSite | ✅ |  |
| **APP-03** Login / auth endpoints rate-limited | ✅ | routes/api.php |
| **APP-04** Mass assignment guarded (no `$guarded = []`) | ✅ |  |
| **APP-05** Access control: every route behind auth + policy/gate or scoped query | ❓ |  |
| **APP-06** MFA for admin accounts (every Laravel app; all users at L2) | ❌ | no admin 2FA (children's medical data) (2026-10-10) |
| **APP-07** Audit log: failed logins + admin/role changes, shipped to Loki | ❓ |  |
| **APP-08** Sensitive personal data encrypted at rest | ❓ |  |
| **APP-09** Production .env verified (APP_ENV=production, APP_DEBUG=false, LOG_LEVEL ≥ warning) | 🟡 | external scan clean; APP_DEBUG=false not confirmed on server (2026-10-10) |
| **APP-10** Hardening tracker in the repo, reviewed in the last 6 months | ❌ | no docs/security-hardening.md |

Project notes on baseline controls (how this app meets them, or why it doesn't):

- **APP-05 (access control).** Route groups in `routes/web.php`: (1) public: `/`, `/guidelines`, `/help`, `/registration` (+ POST, throttled 10/min), `/registration/retrieve` (POST 5/min), `/registration/success/{parent}` (throttle 20/min, proof of payment comes from Stripe, see P-08), `/login`, `/logout`, forgot/reset password. (2) Family routes `/registration/update/{token}` and its tea-roster, review and pay steps: protected only by the random token with a 4-hour expiry (no `signed` middleware, see P-02). (3) `POST /stripe/webhook`: no CSRF, verified by Stripe signature. (4) Admin group `auth` + `EnsureUserIsActive` (`:54`), and every route inside also has its own `can:` atom (view_registrations, export_registrations, import_registrations, view_allergies, view_unallocated, manage_allocations, manage_payment_overrides, manage_users, manage_roles, view_audit_log). The one exception is `/admin/help` (any signed-in user, static help text). (5) `routes/api.php`: `VerifyApiToken:<consumer>` + `throttle:60,1`, one token per consuming app (P-03). No route is missing both a token and a gate. Status 🟡 for the baseline: it is sound, but there is no automated test that walks every route as an unprivileged user, and password re-confirmation is missing (T-A01-3).
- **APP-06 (MFA for admins).** In progress: two-factor sign-in is built on the unmerged branch of PR #69. Not live. Until it merges and is turned on, admin logins (who can read children's medical details) rely on a password alone (8 characters, no breach check, see T-A06-2).
- **APP-07 (audit log).** Admin actions are written to the database table behind `ActivityLogger` (`app/Support/ActivityLogger.php`): user created, updated, deactivated, reactivated, role changed (`UserAdminController.php:72,135,144,180,199`); role created, updated, deleted (`RoleController.php:50,93,127`); completed password resets (`ResetPasswordController.php:65`). Payment overrides have their own table (`PaymentOverride`, `AdminController.php:~290`). NOT logged: failed logins, successful logins, logouts, who viewed the allergies/medical page or the parent list (`Log::info` at `AdminController.php:47,69` has no user and no mention of who), who exported the CSV or ran an import, and API pulls by the two consuming apps. Only the Laravel log file (`LOG_LEVEL=debug` live) and the database are used; nothing is shipped to Loki (no shipping known for DreamHost). Status stays 🟡 or ❌ on the scorecard until failed logins and medical/export reads are recorded.
- **APP-08 (encryption at rest).** Not met. `git grep -n "encrypted" app` finds no `encrypted` cast. `children.allergies` and `children.special_needs` (medical), `children.first_name/last_name`, and parents' names, emails, phones, emergency contact and postcode are plain text columns (`app/Models/Child.php:46-52` casts only integers). Dates of birth were already replaced by an age (`database/migrations/2026_12_18_000002_replace_children_date_of_birth_with_age_at_april.php`), which is a good data-minimisation step. Encrypting the two medical columns would break the SQL `LOWER(TRIM(...))` filter in `AdminController.php:83` and the CSV import normalisation, so it needs a small redesign (filter in PHP). Shared hosting disk and database backups are not encrypted by this app.
- **APP-09 (production .env, live facts 2026-12-30).** Good: `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `BCRYPT_ROUNDS=12`, `APP_URL` https, `SESSION_LIFETIME=120`. Findings: `LOG_LEVEL=debug` (control wants warning or higher; with the link-logging in T-A09-1 this puts live tokens in the log), `SESSION_ENCRYPT=false` (T-A04-2), `QUEUE_CONNECTION=sync` (fine for this size, but no failed-job record), `CACHE_STORE=database`. Not confirmed: whether `GOOGLE_ANALYTICS_ID` is set live (P-01), and whether `STRIPE_WEBHOOK_SECRET` is set (P-07). Fix for the baseline: `LOG_LEVEL=warning`.
- **SC-09 (CDN libraries in views).** Eleven tags, all with exact version and `integrity=` + `crossorigin="anonymous"`: `resources/views/admin/allergies.blade.php:68` jQuery 3.6.0, `:69` jquery.dataTables 1.13.4, `:70` dataTables.bootstrap5 1.13.4; `admin/parent_child_list.blade.php:92` dataTables.bootstrap5.min.css 1.13.4, `:93` jQuery 3.7.1, `:94` jquery.dataTables 1.13.4, `:95` dataTables.bootstrap5 1.13.4; `admin/payment_override.blade.php:120` dataTables CSS, `:121` jQuery 3.7.1, `:122` jquery.dataTables, `:123` dataTables.bootstrap5. Total: 3 + 4 + 4 across 3 views. Bootstrap itself is already in the Vite bundle (`layouts/app.blade.php:115`). The vendor tag `layouts/app.blade.php:119` (googletagmanager.com) is covered by P-01. Fix: install `jquery` and `datatables.net-bs5` from npm and import in `resources/js/app.js`.
- **NET-04 (CSP).** No Content-Security-Policy anywhere: `SecurityHeaders.php:7-12` says it was left out on purpose because of the CDN scripts and Google Analytics, and live `/login` has none (also no Permissions-Policy). OPS-17 will add a report-only policy; enforcing needs the CDN libraries bundled (SC-09), inline scripts moved or nonced (the layout and `update.blade.php` have inline `<script>`), and a decision on Google Analytics (P-01). Enforcing CSP would also limit damage if a CDN were compromised on admin pages that show medical data.

---

## 2. Common Laravel items

### A01 Broken access control

#### T-A01-1 🟠 Route-model binding is scoped to the owner or tenant (no IDOR)
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** Every id route is either admin-only or token-gated. Admin: `routes/web.php:54-100` (`auth` + `EnsureUserIsActive` + a `can:` atom per route). Families: update/wizard routes look the family up by its own 64-char token (`ParentModel::forUpdateToken`, `app/Models/ParentModel.php:~110`), and `handleUpdate` only touches children whose id is in the family's own list (`RegistrationController.php:~296-305`). Users/roles have no owner (one organisation), so they are gated by `manage_users`/`manage_roles`. One leftover: the success page takes a bare parent id (see P-08). Did not find a feature test that has family B edit family A's child id; worth adding.
- **Why:** `/things/{thing}` resolves any ID. Without a policy or scoped binding, users can read or edit other users' records by changing the number.
- **Check:** every resource route has `->can()`, `$this->authorize()`, or `scopeBindings()`; feature test with a second user gets 403/404.
- **Fix:** policies + `Route::scopeBindings()`; one cross-user feature test per resource.
- **Refs:** A01:2025 · ASVS V8.2 · Guide 3.1–3.3

#### T-A01-2 🟠 Users can't escalate their own role, and role changes take effect immediately
- **Status:** 🟡 · **Evidence:** Good: `role_id` is not in `$fillable` (`app/Models/User.php:215-219`); role changes only happen in `UserAdminController::update` (`:96`), are audit-logged as `user.role_changed`, and the last-administrator guard (`app/Support/AdminSafety.php`) stops lock-out. Role is read from the database on every request (`User::hasPermission`, `:263-278`), so a change is immediate, and `EnsureUserIsActive` drops deactivated users at once. Gap: nothing stops someone who holds `manage_users` from moving themselves into the Administrator role (no self-edit check at `UserAdminController.php:96-110`). That makes `manage_users` as powerful as `manage_roles`. Fix: forbid changing your own role, or require `manage_roles` to assign a role with more atoms than your own.
- **Why:** role editors often let an admin grant themselves more, and cached permissions survive in live sessions.
- **Check:** role/permission fields are absent from `$fillable` of `User`; role-change endpoint forbids editing self; sessions are invalidated on change.
- **Fix:** separate gated endpoint for role changes; `AuthenticateSession` + bump a session version on change.
- **Refs:** A01:2025 · ASVS V8.3

#### T-A01-3 🟡 Sensitive actions require password re-confirmation `L2`
- **Status:** ❌ · **Evidence:** `git grep -n "password.confirm" app routes` finds nothing. Add-user, deactivate, role edit/delete, payment override, CSV import and CSV export (which includes medical details) all run on the live session alone. Fix: `password.confirm` on those routes.
- **Why:** a hijacked or unattended session shouldn't be able to change email, password, MFA, or delete data.
- **Fix:** `password.confirm` middleware on those routes.
- **Refs:** A01:2025 · ASVS V6.2

#### T-A01-4 🟡 Downloads, exports and magic links use signed, expiring URLs
- **Status:** 🟡 · **Evidence:** CSV export is `auth` + `can:export_registrations` and streamed, never stored in `public/` (`AdminController.php:375-382`). The year-end backup files are written `0600` (`app/Services/YearEndBackup.php:15`); the target directory is a command argument, so I can't tell where it is. The emailed update link is built with `URL::temporarySignedRoute` (`RegistrationController.php:~226`) but the route has no `signed` middleware (`routes/web.php:40-41`), so the signature is never checked: only the random token and the 4-hour expiry protect it, and the token is not cleared after use. See P-02.
- **Why:** guessable download URLs leak documents; non-expiring magic links are permanent passwords.
- **Fix:** `URL::temporarySignedRoute()` + `signed` middleware; single-use tokens for login links.
- **Refs:** A01:2025 · ASVS V8

### A02 Security misconfiguration

#### T-A02-1 🟠 TrustProxies lists only the real proxy/CDN
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** `bootstrap/app.php:13-17` has no `trustProxies`, so no proxy is trusted. That is right for DreamHost shared hosting, where Apache serves the request directly: `X-Forwarded-*` from clients is ignored, and HSTS is sent (`SecurityHeaders.php:97`) which only happens when `isSecure()` is true. Re-check if the site ever goes behind Cloudflare or another proxy.
- **Why:** trusting every proxy (`*`/`null`) lets clients spoof `X-Forwarded-For` (rate-limit bypass, fake IPs in audit logs) and `X-Forwarded-Proto`.
- **Fix:** `trustProxies(at: [...])` in `bootstrap/app.php` with the actual Caddy/CDN ranges.
- **Refs:** A02:2025 · ASVS V13

#### T-A02-2 🟠 CORS limited to known origins
- **Status:** 🟡 · **Evidence:** There is no `config/cors.php`, so the framework default applies (from memory: `api/*` with `allowed_origins ['*']`, no credentials; could not confirm because `vendor/` isn't installed in this working copy). The only API routes use a Bearer token and are called server-to-server, so the risk is low. Fix: publish `config/cors.php` with `allowed_origins => []`.
- **Why:** `allowed_origins: ['*']` on authenticated APIs lets any site script them.
- **Fix:** explicit origins in `config/cors.php`; no `supports_credentials` with wildcards.
- **Refs:** A02:2025 · ASVS V3.4

#### T-A02-3 🟡 HTTPS forced in the app, not just at the edge
- **Status:** ✅ 2026-12-30, fixed on branch security/ops-12-hardening: `URL::forceScheme('https')` in production in `AppServiceProvider::boot()` · **Evidence:** `git grep -nE "forceScheme|forceHttps" app bootstrap` finds nothing. Links are correct today because Apache terminates TLS itself (`route()` and `temporarySignedRoute` come out as https; live `APP_URL` is https). One line in `AppServiceProvider::boot()` would make it safe against a future proxy.
- **Why:** generated URLs (emails, redirects, signed links) come out as `http://` behind a TLS-terminating proxy.
- **Fix:** `URL::forceScheme('https')` when `app()->isProduction()`.
- **Refs:** A04:2025 · ASVS V12 · Guide 7

#### T-A02-4 🟡 Dev tools absent or locked down in production
- **Status:** 🟡 · **Evidence:** `composer.json` lists Dusk, Pail, Sail and Collision under `require-dev` only; no Telescope, Debugbar or Horizon. Could not confirm the live `vendor/` was built with `--no-dev` (deploy is upload-on-top; see `docs/deployment.md`). Live: `APP_DEBUG=false`, no `/phpinfo`.
- **Why:** Telescope, Debugbar, Ignition, Horizon or `/phpinfo` expose requests, queries and secrets.
- **Check:** `composer show --no-dev` doesn't list them, or their gates deny non-admins.
- **Refs:** A02:2025 · Guide 6.4

#### T-A02-5 🔵 Boot fails loudly if `APP_KEY` is missing or default
- **Status:** ✅ 2026-12-30, fixed on branch security/ops-12-hardening: production boot throws a RuntimeException if `app.key` is empty · **Evidence:** `.env.example:3` has `APP_KEY=` blank; the framework refuses to encrypt without a key, but nothing in `AppServiceProvider::boot()` checks for a missing or example key. Low risk: nothing medical is encrypted with the key today (see APP-08), only cookies and sessions. Fix: a 3-line guard.
- **Why:** a blank/example key makes encrypted cookies and `encrypted` casts forgeable.
- **Fix:** guard in `AppServiceProvider::boot()` for production.
- **Refs:** A04:2025 · Guide 6.3

### A03 Software supply chain

#### T-A03-1 🟠 No CDN scripts without Subresource Integrity, or bundle them
- **Status:** ✅ 2026-12-30, fixed on branch security/ops-12-hardening: jQuery 3.7.1 and DataTables 1.13.4 (bs5) bundled via `resources/js/admin-tables.js`; the three views use `@vite` (the allergies page moves from jQuery 3.6.0 to 3.7.1) · **Evidence:** Admin views load jQuery 3.6.0/3.7.1 and DataTables 1.13.4 from CDNs, all with exact versions plus `integrity=` and `crossorigin` (list under SC-09). So they are pinned and SRI-checked, but still not bundled, so Dependabot can't see them (also two different jQuery versions). The Google Analytics tag is a vendor script and cannot have SRI (see P-01). Fix: `npm i jquery datatables.net-bs5`, import in `resources/js/app.js`.
- **Why:** a compromised or floating CDN tag (`@3.x.x`) runs arbitrary JS on every page.
- **Fix:** bundle through Vite, or pin exact versions with `integrity=` + `crossorigin`.
- **Refs:** A03:2025 · A08:2025 · ASVS V3.6

#### T-A03-2 🟡 No abandoned or end-of-life packages
- **Status:** 🟡 · **Evidence:** Not checked: needs `composer show --abandoned` / `npm outdated`, and I was told no network and `vendor/` isn't installed here. CI runs `composer audit` (SC-02 ✅). Run the two commands in CI or on the desktop.
- **Why:** abandoned packages never get security fixes (Dependabot can't bump what upstream stopped releasing).
- **Check:** `composer outdated --direct --strict`, `composer show --abandoned`, `npm outdated`; review anything unmaintained > 2 years.
- **Refs:** A03:2025 · E8 Patch applications

### A04 Cryptographic failures

#### T-A04-1 🟡 Passwords hashed with bcrypt/argon only; no legacy hashes accepted
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** `password` is cast `hashed` (`app/Models/User.php:241`); `git grep -nE "md5|sha1\(|crypt\(" app` finds nothing; no legacy-hash fallback; live `BCRYPT_ROUNDS=12`. Login uses `Auth::attempt` only (`AuthController.php:45`).
- **Why:** legacy MD5/SHA fallbacks make a database leak instantly crackable.
- **Fix:** rehash on login, then remove the fallback after a deadline.
- **Refs:** A04:2025 · ASVS V11 · Guide 2.2

#### T-A04-2 🟡 Session payload encrypted, no credentials in seeders or code `L2`
- **Status:** 🟡 2026-12-30, partly fixed on branch security/ops-12-hardening: `DatabaseSeeder` refuses to run in production; still open: `SESSION_ENCRYPT=true` in the live `.env` · **Evidence:** Live `SESSION_ENCRYPT=false` (and `config/session.php:50` defaults to false). Sessions are in the database, so a database leak exposes session payloads (user id, flash data, CSRF token). Also `database/seeders/DatabaseSeeder.php:19` creates `test@example.com` with the password `secret123` plus 100 fake children and has no production guard; nothing in the docs says `db:seed` is run live, but one wrong command would add a known login (it has no role, so no permissions). Fix: `SESSION_ENCRYPT=true` in the live `.env` (logs everyone out once), and `if (app()->isProduction()) return;` in the seeder.
- **Fix:** `SESSION_ENCRYPT=true`; seeders read passwords from env or generate random ones.
- **Refs:** A04:2025 · ASVS V13

### A05 Injection and XSS

#### T-A05-1 🔴 No raw SQL built from input
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** `git grep -nE "DB::(raw|select|statement)|whereRaw|orderByRaw|selectRaw" -- app routes` finds one real use: `AdminController.php:83` (`whereRaw("LOWER(TRIM({$column})) != ?", ['none'])`). `$column` is only ever the literals `'allergies'` or `'special_needs'` (`:55-56`) and the value is bound. `DbConvertTimestamps.php` uses `DB::select` in an artisan command with a quoting helper. The search box in `AdminController::searchRelocation` uses bound `like` (`:130-135`).
- **Check:** `git grep -nE "DB::(raw|select|statement)|whereRaw|orderByRaw|selectRaw"`: each uses bindings, never interpolation.
- **Refs:** A05:2025 · ASVS V1.2 · Guide 4.1

#### T-A05-2 🟠 No unescaped output of user data
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** `git grep -nE "\{!!|x-html|v-html|innerHTML|\.html\(" -- resources` finds two: `guidelines.blade.php:728` (`{!! $rosterContactVia !!}`, built from config and passed through `e()` at `:725`) and `registration/update.blade.php:555` (`innerHTML` template that only interpolates a numeric `childIndex`). Everything else uses `{{ }}`, including the allergies page and the mail views.
- **Check:** `git grep -nE "\{!!|x-html|v-html|innerHTML|\.html\("` in `resources/`: each one is a trusted constant or sanitised. Mail templates included.
- **Refs:** A05:2025 · ASVS V1.3 · Guide 5.1

#### T-A05-3 🟠 All input validated with Form Requests (types, lengths, enums)
- **Status:** 🟡 2026-12-30, partly fixed on branch security/ops-12-hardening: `max:1000` on allergies and special needs, `max:10` children; still open: per-row validation of the CSV import · **Evidence:** Public forms use `RegistrationRequest` (`app/Http/Requests/RegistrationRequest.php:31-60`) and `validated()` for children; admin forms use inline `validate()` with `Rule::in`/`exists`. No `$request->all()` into a model. Gaps: `children.*.allergies` and `special_needs` have no `max` (`:57-58`); `children` has no `max` count (`:47`); the CSV import validates only the file, not each row (`RegistrationController.php:~398-470`, a missing column gives a 500). Admin-only, so low.
- **Fix:** no `$request->all()` into models; `validated()` only.
- **Refs:** A05:2025 · ASVS V2 · Guide 4.2

#### T-A05-4 🟠 File uploads validated and stored safely
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** The only upload is the admin CSV import: `required|file|mimes:csv,txt|max:5120` (`RegistrationController.php:~398`), read from PHP's temp path and never stored. `git grep -nE "->store\(|storeAs|move\(" app` finds nothing. `public/` has only the listed static files.
- **Why:** an uploaded `.php` or SVG in `public/` is a web shell or stored XSS.
- **Fix:** `mimes`/`max` rules, random filenames, store on a non-public disk, serve via a controller.
- **Refs:** A05:2025 · ASVS V5 · T1505.003

#### T-A05-5 🟡 No free-form client-log or redirect endpoints
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** No client-log endpoints. The one user-influenced redirect (`AdminController.php:202-206`) only accepts paths starting `/admin/`. `redirect()->intended` is Laravel's own same-site store.
- **Why:** unauthenticated log endpoints allow log forging; `?redirect=` allows open redirects in phishing.
- **Fix:** auth + length limits + newline stripping; redirect only to named routes or same host.
- **Refs:** A09:2025 · A01:2025 · Guide 4.5

### A06 Insecure design

#### T-A06-1 🟠 Password reset is throttled, single-use and expires
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** Laravel's broker: 60-minute expiry and 60-second throttle (`config/auth.php:95-101`), route throttle 5/min (`routes/web.php:122`), same neutral message for known and unknown emails (`ForgotPasswordController.php:~28`), deactivated accounts can't reset (`deactivated_at => null` in the lookup). Tokens are single-use via `Password::reset`. Side issue: the unknown-email branch logs the typed email (see T-A09-1).
- **Fix:** Laravel's broker defaults (60 min, throttle) and the same response for known and unknown emails.
- **Refs:** A06:2025 · ASVS V6.4

#### T-A06-2 🟡 Password rules: length ≥ 12, breached-password check
- **Status:** 🟡 2026-12-30, partly fixed on branch security/ops-12-hardening: `Password::defaults` is now min 12 + letters + numbers; `uncompromised()` deliberately not added (external API call) · **Evidence:** `app/Providers/AuthServiceProvider.php:24`: `Password::min(8)->letters()->numbers()`. No length of 12 and no `uncompromised()`. The login form also accepts `min:6` (`AuthController.php:39`, harmless). These accounts can read children's medical data. Fix: `Password::min(12)->uncompromised()`; existing users are not affected until they next reset.
- **Fix:** `Password::defaults(fn () => Password::min(12)->uncompromised())`.
- **Refs:** A07:2025 · ASVS V6.2 · Guide 2.2

### A07 Authentication failures

#### T-A07-1 🟠 Session regenerated on login, invalidated on logout and password change
- **Status:** 🟡 · **Evidence:** Good: session regenerated on login (`AuthController.php:61`), invalidated on logout (`:110-114`), deactivated users thrown out at once (`EnsureUserIsActive`). Gaps: no `AuthenticateSession` and no `logoutOtherDevices` after a password reset (`ResetPasswordController.php:52-57` only rotates `remember_token`), so an old database session lives on up to 120 minutes; `Auth::attempt(..., $request->filled('remember'))` (`:45`) gives admins a 5-year remember cookie (Laravel default) on an app with children's medical data. Fix: add `AuthenticateSession` to the admin group, and consider removing "remember me".
- **Fix:** `$request->session()->regenerate()` on login; `Auth::logoutOtherDevices()` on password change; `AuthenticateSession` middleware.
- **Refs:** A07:2025 · ASVS V7 · Guide 2.4

#### T-A07-2 🟡 Lockout after repeated failures; login errors don't reveal whether the user exists
- **Status:** 🟡 · **Evidence:** Login is `throttle:10,1` per IP (`routes/web.php:109-110`) and the error is generic (`AuthController.php:68-70`). There is no per-account lockout, and failed logins are not recorded anywhere (see APP-07). Fix: log failures (IP, email hash) and add a per-email `RateLimiter`.
- **Refs:** A07:2025 · ASVS V6.3 · T1110 · Guide 2.5

#### T-A07-3 🟡 API tokens expire and are revoked on logout
- **Status:** ➖ · **Evidence:** No Sanctum or user API tokens (`composer.json`). The two shared integration tokens are covered by P-03.
- **Fix:** `sanctum.expiration`; delete tokens on logout/password change. ➖ if the app has no API tokens.
- **Refs:** A07:2025 · ASVS V9 · Guide 2.6

### A08 Software and data integrity

#### T-A08-1 🟡 Outbound HTTP has timeouts; webhooks verify signatures
- **Status:** 🟡 2026-12-30, partly fixed on branch security/ops-12-hardening: tea-roster client has `connectTimeout(2)`; still open: Stripe client timeout/retries (P-07) · **Evidence:** Webhook: `Webhook::constructEvent` with the signing secret (`StripeWebhookController.php:143-147`), 400 on a bad signature, 503 if the secret is missing (`:136-139`); tests in `tests/Feature/StripePaymentSafetyTest.php:115-150`. Outbound: `TeaRosterClient.php:44-51` sets `timeout(5)` but no `connectTimeout`; the Stripe SDK has no timeout or retry set (`CheckoutPayments.php:36,68`; SDK defaults apply). See P-06 and P-07.
- **Why:** no timeout = one slow partner exhausts PHP workers; unsigned webhooks (Stripe etc.) can be forged.
- **Fix:** `Http::timeout(10)->connectTimeout(5)`; verify `Stripe-Signature` / HMAC.
- **Refs:** A08:2025 · ASVS V10

### A09 Logging and alerting

#### T-A09-1 🟡 No secrets or sensitive personal data in logs
- **Status:** ✅ 2026-12-30, fixed on branch security/ops-12-hardening: update link and typed email no longer logged; other `Log::` calls checked and log ids only; still set live `LOG_LEVEL=warning` (T-A09-2) · **Evidence:** `Mail/UpdateRegistrationLink.php:33` logs the whole update URL, which contains the 64-char token, at info level: `Log::info("Queueing UpdateRegistrationLink mail for link={$url}")`. This contradicts the comment at `RegistrationController.php:~230` ("Do NOT log $url"). Live `LOG_LEVEL=debug`, so every link ends up in `storage/logs`. Also `ForgotPasswordController.php:49-52` logs the typed email address. Model hooks log ids only (`Child.php:62-68`, `ParentModel.php:70-76`) and `AdminController.php:47,69` log counts only, which is good. Fix: delete the URL from the log line, log the email as a hash or not at all.
- **Check:** grep `Log::` calls for passwords, tokens, passport/medical fields; mask them.
- **Refs:** A09:2025 · ASVS V16

#### T-A09-2 🟡 Failed queue jobs and errors surface somewhere you'll see
- **Status:** 🟡 · **Evidence:** Live `QUEUE_CONNECTION=sync`, so there are no failed jobs to watch; errors go to `storage/logs/laravel.log` on DreamHost with no Loki shipping known. Nothing alerts on a 500 or a failed webhook. Fix: add an uptime/error check or ship the log; set `LOG_LEVEL=warning`.
- **Fix:** errors land in Loki (Alloy pull) and an alert/daily-check line; `queue:failed` monitored.
- **Refs:** A09:2025 · A10:2025

### A10 Exceptional conditions and SSRF

#### T-A10-1 🟡 Outbound URLs never built from user input without an allowlist
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** `git grep -nE "Http::|file_get_contents|curl_" app` finds only `TeaRosterClient.php:44`, whose host comes from `config('services.tea_roster.url')` and a fixed path. The one user-supplied id sent to Stripe (`session_id`) must start with `cs_` (`RegistrationController.php:143`).
- **Why:** user-controlled hosts/paths in `Http::get()` or PDF renderers reach internal services (SSRF).
- **Refs:** A01:2025 (SSRF) · ASVS V1.3

#### T-A10-2 🟡 Errors fail closed and show generic pages
- **Status:** ✅ 2026-12-30, already in place · **Evidence:** `git grep -nE "catch \(" app` shows only narrow catches (`ModelNotFoundException`, `UniqueConstraintViolationException`, Stripe/Connection exceptions, a `Throwable` in two artisan commands). None return success from an auth or permission path. `hasPermission` returns false on any missing role (`User.php:272-274`). Live `APP_DEBUG=false`; `resources/views/errors/` doesn't exist, so Laravel's plain generic pages are used.
- **Why:** catch-all `try { … } catch { return true; }` in auth/permission code grants access on error.
- **Check:** grep auth/policy code for swallowed exceptions; custom 403/404/500 views.
- **Refs:** A10:2025 · ASVS V16

---

## 3. Project-specific items

#### P-01 🟠 Google Analytics script runs on pages that carry tokens and children's data
- **Status:** ✅ 2026-12-30, fixed on branch security/ops-12-hardening: the gtag block only renders on routes in `custom.tracking.analytics_routes` (home, guidelines, help, registration.form, registration.retrieve); the `GOOGLE_ANALYTICS_ID` live value is still unchecked · **Evidence:** `resources/views/layouts/app.blade.php:118-129` loads `https://www.googletagmanager.com/gtag/js` and `gtag('config', ...)` on every page that extends the layout, when `GOOGLE_ANALYTICS_ID` is set (`config/custom.php:28`). That includes `/registration/update/{token}` and its steps, the success page, and the admin pages (allergies, parent list). By default gtag sends the full page URL to Google, so the 64-char update token reaches a third party. Google is not on the approved vendor list (Stripe, Square, reCAPTCHA, Maps). Whether the ID is set live: not checked, confirm in the live `.env`. `SecurityHeaders.php:7-12` mentions it as a reason for having no CSP.
- **Why:** a third-party script on a page that shows a child's allergies can read the whole page, and the URL leaks a live account-access token.
- **Fix:** remove it, or load it only on `/`, `/guidelines` and `/help` (not on `registration/update/*`, `registration/success/*`, `/admin/*`, login) and send a fixed `page_location`; record the decision under *Decisions*. Size S.
- **Refs:** A02:2025 · A08:2025 · ASVS V3.6 · NET-04

#### P-02 🟠 Emailed "update your registration" link: not single-use, signature never checked, token in the log
- **Status:** 🟡 · **Evidence:** the link is `URL::temporarySignedRoute('registration.update', +4h, ['token' => 64 random chars])` (`RegistrationController.php:~222-228`, expiry from `config('auth.registration_link_expiration', 4)`, default in code). Problems: (1) the route has no `signed` middleware (`routes/web.php:40-41`), so only the token is checked (`ParentModel::forUpdateToken`, `app/Models/ParentModel.php:~108`); the signature is decoration. (2) The token is stored in plain text (`parents.update_token`) and is not cleared after the family saves or pays, so it works as often as needed for 4 hours, and the email goes to both parents. (3) `Mail/UpdateRegistrationLink.php:33` writes the full URL to the log (T-A09-1). (4) Anyone who knows a registered email can request a new link (5/min per IP) which replaces the current token, cutting off the real family's open session. (5) The page behind it shows the children's allergies and special needs. `docs/security.md` still says the link is signed and `payment_token` is single-use; that is out of date.
- **Why:** the link is a password to the family's contact and medical details; the log copy and reuse window make it easy to leak and replay.
- **Fix:** stop logging the URL (S); add `signed` middleware or drop the claim in `docs/security.md` (S); clear `update_token` when payment completes and shorten to about 60 minutes (S); hash the token in the database (M).
- **Refs:** A01:2025 · A07:2025 · ASVS V6.4, V7 · Guide 2.6

#### P-03 🟠 Integration APIs for attendance and tea-roster use static shared tokens
- **Status:** 🟡 · **Evidence:** `routes/api.php:14-24`, `app/Http/Middleware/VerifyApiToken.php:29-68`. Good: `hash_equals` over every configured token (no early exit), empty token never matches, fails closed with 401, each route names its one consumer and a valid token for another gets 403, throttle 60/min. Data: `/integration/changes` (attendance) returns student number, first and last name and class for paid children only, explicit column list (`ChangesController.php:288-295`); `/integration/parents` (tea-roster) returns every registered household's guardian names, emails, phones and tea-roster answers (`ParentsController.php:354-360, 409-440`), no children, no addresses, no medical. Gaps: tokens live in `.env` (`config/integration.php:475-478`) with no expiry or rotation date; `integration_consumer` is set (`VerifyApiToken.php:43`) but never logged, so there is no record of which app pulled what and when; throttle is per IP only, with no IP allowlist; `?since=` is not validated (bound, so safe, but a bad value gives odd results); no pagination (full roster when `since` is empty).
- **Why:** a leaked tea-roster token exposes every parent's email and phone; with no call log a leak would go unnoticed.
- **Fix:** log consumer, route and row count on each call (S); put a rotation date in the estate tracker and rotate yearly (S); validate `since` as a date (S); optional `.htaccess` IP allowlist if the apps have fixed IPs (S).
- **Refs:** A01:2025 · A07:2025 · ASVS V13 · Guide 2.6

#### P-04 🟠 Medical details are readable through more than one permission, and reads aren't audited
- **Status:** 🟡 2026-12-30, partly fixed on branch security/ops-12-hardening: CSV download blanks Allergies/SpecialNeeds without `view_allergies`, sends `no-store, private`, and writes an `export.csv` audit entry; still open: audit who views the allergies page and parent list (`AdminController` anonymous `Log::info`) · **Evidence:** the allergies page needs `view_allergies` (`routes/web.php:63-64`), but the CSV export needs only `export_registrations` (`:57-58`) and its columns include `Allergies` and `SpecialNeeds` (`FamilyCsvExporter.php:15-22, 69-70`), so a role with export but without `view_allergies` still gets medical data; the parent list may also show them (`view_registrations`, not checked in the view). Reads are not in the audit trail: `AdminController.php:47,69` write an anonymous `Log::info` line (no user), and the export (`:375-382`) writes nothing. The streamed download has no `Cache-Control: no-store` (`git grep -n "no-store" app` finds nothing). Roles are edited in the app, so which role holds which atom live was not checked.
- **Why:** children's medical data should need one clear permission and leave a trail of who read or exported it.
- **Fix:** require `view_allergies` as well for the export columns (or drop the two columns unless held) (S); call `ActivityLogger::adminAction('export.csv' / 'medical.viewed')` with the actor (S); add `no-store` on those responses (S).
- **Refs:** A01:2025 · A09:2025 · ASVS V8, V16 · APP-07

#### P-05 🟡 CSV export doesn't neutralise spreadsheet formulas
- **Status:** ✅ 2026-12-30, fixed on branch security/ops-12-hardening: `FamilyCsvExporter::safeCell` prefixes `'` to cells starting with `=`, `@`, tab, CR, or `+`/`-` unless numeric/phone-like (also covers the year-end backup) · **Evidence:** `FamilyCsvExporter.php:~64-90` writes names, school and allergy text straight to `fputcsv`. Those values come from the public registration form. A parent who types `=HYPERLINK(...)` or `=cmd|...` as a child's name or allergy would run it when an admin opens the file in Excel or Sheets.
- **Why:** CSV injection from an anonymous public form into an admin's spreadsheet.
- **Fix:** prefix any cell starting with `=`, `+`, `-`, `@`, tab or CR with a single quote in the exporter (also used by the year-end backup). Size S.
- **Refs:** A05:2025 · CWE-1236

#### P-06 🟡 Tea Roster client: no connect timeout and no failure cache
- **Status:** 🟡 2026-12-30, partly fixed on branch security/ops-12-hardening: `connectTimeout(2)` added; still open: cache the failure for 60 seconds · **Evidence:** `app/Services/TeaRosterClient.php:44-51`: `timeout(5)` only, no `connectTimeout`, no retry (good), `Http::` errors other than `ConnectionException` return a response and are logged (`:63-66`). A last-good copy is kept forever (`:41`) and used on failure, so enrolment still works (good, and the code comments say this is intended). But a failure is not cached, so while tea-roster is down every wizard page waits up to 5 seconds before falling back, using a PHP worker on a shared host. Token and URL come from config and the call only receives dates, no personal data (good).
- **Fix:** `connectTimeout(2)` and cache the failure for 60 seconds. Size S.
- **Refs:** A08:2025 · A10:2025 · ASVS V10

#### P-07 🟡 Stripe checkout and webhook: sound, but the webhook isn't confirmed live
- **Status:** 🟡 · **Evidence:** amount is calculated server-side (`CheckoutPayments.php:50`, `RegistrationFee`), the success page asks Stripe about the session and checks `client_reference_id` matches the family (`RegistrationController.php:~156-160`), `record()` is idempotent under a row lock with a unique `stripe_session_id` (`CheckoutPayments.php:78-135`), the webhook verifies the signature (`StripeWebhookController.php:143-152`), and `tests/Feature/StripePaymentSafetyTest.php` covers forged, unpaid, other-family and double-return cases. No card data touches the app (hosted Checkout). Open: the live `STRIPE_WEBHOOK_SECRET` was not checked; with it unset the endpoint answers 503 and payments are only recorded when the parent returns to the success page. The Stripe SDK has no explicit timeout or retries. The webhook route has no throttle (cheap to reject, low).
- **Fix:** add the endpoint in Stripe and set `STRIPE_WEBHOOK_SECRET` live (S, planned); `Stripe::setMaxNetworkRetries(2)` and a client timeout (S).
- **Refs:** A08:2025 · ASVS V10 · Guide 5

#### P-08 🔵 Success page reveals which family ids exist
- **Status:** ❌ · **Evidence:** `RegistrationController.php:139` uses `ParentModel::findOrFail($parentId)`: ids that don't exist give 404, ids that exist give a redirect with an error. Ids are sequential and the route is public (throttle 20/min, `routes/web.php:27-29`). Only existence leaks; the page itself needs a Stripe session belonging to that family.
- **Fix:** `find()` and redirect for both cases. Size S.
- **Refs:** A01:2025 · ASVS V8

#### P-09 🟡 Public sign-up and "send me a link" have only IP throttling
- **Status:** ❌ · **Evidence:** `POST /registration` is `throttle:10,1` and `POST /registration/retrieve` is `throttle:5,1` (`routes/web.php:24-25, 38`). No CAPTCHA or honeypot (`git grep -niE "recaptcha|honeypot" -- app resources routes` finds nothing). A bot can create parents and children and use up student numbers (`StudentNumbers`), and can make the app email an update link to any registered family repeatedly (each request also replaces their token, P-02). Email goes to both parents.
- **Fix:** reCAPTCHA (an approved vendor) or a honeypot plus a per-target-email limit on link emails (e.g. 3/hour). Size M.
- **Refs:** A06:2025 · ASVS V2.4 · T1110

---

## Decisions and accepted risks

| Date | Item | Decision | Why |
|---|---|---|---|
| 2026-12-18 | APP-08 | Dates of birth were replaced by an age at 30 April (`database/migrations/2026_12_18_000002_replace_children_date_of_birth_with_age_at_april.php`, PR #64). | Keep less personal data about children instead of encrypting it. Medical text columns are still plain (APP-08). |
| 2026-12 | P-03 | Integration API exposes only the fields each app needs, one token per consumer, no children or medical data to tea-roster (`ParentsController.php:343-349`). | Limit what a leaked token can read. |
| 2026-12 | CSP | No CSP set yet, on purpose (`SecurityHeaders.php:7-12`). | CDN scripts and Google Analytics need an allow-list; OPS-17 starts report-only. Not an accepted risk, a known open item (NET-04). |
| 2026-12 | P-06 | Enrolment must work without tea-roster, using the last good copy or skipping the step (`TeaRosterClient.php:14-18`). | A partner outage must not stop registrations. |
| 2026-12-30 | T-A01-2, T-A07-1, T-A07-2 | Deferred until the two-factor branch (PR #69) is merged, because they touch its files (`AuthController.php`, `UserAdminController.php`, `User.php`): self role edit (T-A01-2), `AuthenticateSession` / log out other devices (T-A07-1), failed-login audit + per-email lockout (T-A07-2). | Avoid merge conflicts with PR #69. Not an accepted risk; do them right after it merges. |
| 2026-07 | APP-05 | "Remove" a user means deactivate, never delete (`UserAdminController.php`, `User.php:281-287`). | The audit trail must keep naming a real person. |

## Already good: don't regress

- Admin routes are all behind `auth` + `EnsureUserIsActive` + a per-route `can:` atom; roles are read from the database on every request, so changes and deactivation take effect at once (`routes/web.php:54-100`, `User.php:263-278`).
- `role_id` is not mass-assignable; the last administrator can't be removed or deactivated (`AdminSafety`); role and user changes are audit-logged.
- Every model has an explicit `$fillable`; public forms use a Form Request and `validated()`.
- No raw SQL built from input, no unescaped output of user data (T-A05-1, T-A05-2); `public/` has only static files.
- Stripe: server-side amount, success page verified with Stripe, idempotent payment recording, signed webhook, tests (P-07).
- Integration API: constant-time token check over all tokens, fail closed, one consumer per route, explicit column allowlists (P-03).
- Retrieve-link and forgot-password answers are the same for known and unknown emails; password reset is throttled, expiring and single-use.
- Model hooks log ids only, never names, emails or medical text.
- Dates of birth no longer stored; age is used instead.
- Live headers: HSTS, X-Frame-Options DENY, nosniff, Referrer-Policy, secure + HttpOnly + SameSite cookies, no version leaks; `APP_DEBUG=false`.
