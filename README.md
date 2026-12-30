# Student Registration System

A Laravel web application for managing student registration at a Saturday
school. It handles parent and child information, Stripe payments, email
notifications, and administrative features (lists, CSV import/export).

## Stack

- **Laravel 13** (PHP 8.4)
- **PHP-FPM + Nginx**, **MySQL 8**, **Redis** (cache/session/queue), and a
  **queue worker** — all via Docker Compose.
- **Vite + Tailwind** for assets, **Stripe** for payments.

## Prerequisites

- Docker >= 20 and Docker Compose v2
- Node 18+ on the host (the JS test/build tooling runs on the host; PHP tooling
  runs inside the `app` container)

## Quick start

```bash
cp .env.example .env          # then fill in the custom settings section
make build                    # build the Docker images
make up                       # start the dev stack
make install                  # composer (in container) + npm (host) deps
make db-setup                 # create + migrate the test/dusk databases
make artisan ARGS="migrate"   # migrate the dev database
```

The app is then served at **http://localhost:8090**.

Create an admin user and run post-deploy optimisation: see
[docs/operations.md](docs/operations.md).

Run `make help` to list every target.

## Testing

PHP runs in the `app` container; JavaScript (Vitest) runs on the host; Dusk
drives a Selenium container.

| Goal | Command |
|------|---------|
| Unit + Feature (PHPUnit) | `make test` |
| Just Unit / just Feature | `make test-unit` / `make test-feature` |
| PHP coverage (HTML) | `make coverage` → `tests/coverage/index.html` |
| JS tests (Vitest) | `make js-test` |
| JS coverage (HTML) | `make js-coverage` → `tests/js-coverage/index.html` |
| Browser tests (Dusk) | `make test-dusk` |
| Dusk coverage (which pages are untested) | `make dusk-coverage` |
| Everything | `make test-all` |
| Lint (Pint, read-only) | `make lint` |
| Auto-format (Pint) | `make lint-fix` |

**Databases:** `laravel_db` is dev; `student_reg_test` is the PHPUnit suite;
`student_reg_dusk` is the browser suite. The test database is pinned in
`phpunit.xml` (`force="true"`) and re-asserted by a guard in
`tests/TestCase.php`, so a test run can never touch the dev/prod database. See
[docs/security.md](docs/security.md) for why this guard exists.

## Custom configuration

The app reads school-specific values (name, pricing, minimum child age,
WhatsApp link, Google Analytics id, Stripe secret) from the environment — see
the "Custom settings" block in `.env.example` and `config/custom.php`.

## Admin area

Signed-in staff have an **Admin** menu with:

- **Parents & Child list** — the master roster (searchable, status-filterable).
- **Allergies & Medical** (`/admin/allergies`) — every enrolled student with a
  real allergy or special need (anything other than "None"), with their class
  and contact details, as a quick medical reference.
- **Class Relocation** and **Unallocated Students** — see the allocation
  section below.
- **Import CSV** / **Export CSV** — bulk parent/child data.

## Attendance integration (class allocation + sync API)

When a parent completes payment, each child is **auto-allocated to a class**
from their day-school year, and the sibling **student-attendance** app pulls
that allocation to enrol them. This app is the **source of truth** for
allocations.

- **The rule lives in config** — `config/integration.php` maps each
  `day_school_year` (Pre School … Grade 12) to a class (`Class A`…`Class E`).
  Edit the bands there without touching code.
- **At payment** (`RegistrationController::handleSuccess`), `ClassAllocator`
  sets `children.allocated_dhamma_class` and `allocated_sinhala_class` (both to
  the same class initially).
- **Admins manage allocations** (behind login) via two pages:
  - **Unallocated Students** (`/admin/unallocated`) — paid students still
    missing a class for at least one subject (e.g. a day-school year not in the
    rule).
  - **Class Relocation** (`/admin/class-relocation`) — search any student by
    name or student number and move them to a different class. Parents are
    emailed automatically when a class actually changes.

  Saving on either page bumps `children.updated_at`, which is the sync clock.
- **The confirmation email** tells parents the allocated class.
- **The API** (token-gated via `INTEGRATION_API_TOKEN`):
  `GET /api/integration/changes?since=<ts>` returns
  `{ last_changed_at, school_year, count, students:[…], removed:[…] }`. `students` are the
  paid children and their allocated classes (the consumer **upserts** these);
  `removed` are student numbers no longer in the paid roster (the consumer
  **deletes** these — e.g. after a payment is reverted, or a family who didn't
  renew). Both are filtered to changes since `?since=` so the attendance app
  only pulls deltas. No parent/contact/DOB data is exposed.
- **"Paid" means paid for the _current_ year.** Families pay annually and the
  year roll-over (`school:start-year`, see [docs/operations.md](docs/operations.md)) flips
  `parents.registration_status` back to `pending` while **keeping** payment
  history — so "has any payment with a `paid_date`" would treat last year's
  families as paid forever. Everything that asks "has this family paid?" goes
  through `Child::scopePaid()` / `scopeUnpaid()`, which scope on
  `registration_status`. Get this wrong and last year's students never drop off
  the attendance roster.
- **Reverting a payment** (admin Payment Override) voids the payments, returns
  the family to pending, **and clears the children's allocations** — so they
  surface in `removed` on the next sync and drop off the attendance roster.

> Email runs inline in production (`QUEUE_CONNECTION=sync`), so no worker is
> needed for the confirmation/allocation email.

## In-app help

The app has two plain-English, screenshot-led help pages (same pattern as the
sibling **student-attendance** app):

- **`/help`** — public parent guide (linked as **Help** in the top nav):
  registering, paying, retrieving the update link, and editing a registration.
- **`/admin/help`** — staff guide (behind login, in the **Admin** menu): the
  family lists, allergies/medical, class placement, payment override, and CSV
  import/export.

Each is a static Blade view (`resources/views/help/{parent,admin}.blade.php`).
The screenshots live in `public/images/help/{parent,admin}/` and are generated
by a Dusk capture (not a regression test), guarded so it never runs in CI. To
refresh them after a UI change:

```bash
make dusk-up
DOCS_SCREENSHOTS=1 make dusk ARGS="tests/Browser/HelpScreenshotsCapture.php"
make dusk-down
```

## Performance and safety (OPS-67, 30 Dec 2026)

What changed:

- New `LogSlowRequests` middleware writes one warning line (method, route name or path, status, duration in ms) for any request slower than `SLOW_REQUEST_MS` (default 5000). It never logs the query string, body or user data. DreamHost logs have no response times, hence this.
- Values printed inside inline JavaScript (`childIndex`, the Google Analytics id) now use `@json`.
- The deploy guide now has a safe order: `vendor.new/` swap, `artisan down`, `optimize:clear`, `migrate`, `optimize`, `up`; re-run `optimize` after any `.env` change; OPcache `validate_timestamps` stays On. See [docs/deployment.md](docs/deployment.md).

Measurements (live, read-only, 22 to 29 Dec 2026 access logs):

- **student-registration:** 15,155 requests in 8 days, 12,124 of them the uptime monitor; 209 distinct IPs; 0 login attempts by POST outside normal use, no login hammering; 22 probe requests for `.env`/`wp-`/`.git` style paths (all 404/blocked); 1 server error (29 Dec, during a library upload); no scraper worth blocking. Public folder clean.
- **All four apps:** no IP blocks needed; login and API routes are throttled (after this change); raw Blade output: registration 1 (escapes its value with `e()`, safe), the others 0.

## Documentation

- [docs/deployment.md](docs/deployment.md) — production deploy checklist for
  the shared server (no Docker; files-on-top).
- [docs/operations.md](docs/operations.md) — admin SQL/PHP snippets, the
  year-end roll-over and backups, reports, admin-user creation.
- [docs/security.md](docs/security.md) — security review, fixes, and
  recommended follow-ups.

## TODO

- Handle the 0-children case in the UI and backend.
- Add `ChildTest` / `PaymentTest` / `StudentNumberTrackerTest`.
- Remove the DOB field if not needed.
- Prevent form bounce issues.
- Implement the "yes, I want to subscribe" email functionality.
