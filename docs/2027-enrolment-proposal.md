# 2027 enrolment: re-enrol + tea-roster availability

Status: **built 2026-12-18; goes live in January 2027 after review, before the school year starts** (REG branch `fix/per-child-paid`, TR branch `fix/2027-roster`).
Drafted 2026-11-30. Pre-2027 findings verified in code 2026-11-30. Covers student-registration (REG) and
tea-roster (TR); student-attendance (ATT) needs no changes.

## Goals

1. A returning parent sees last year's details pre-filled, edits, and re-enrols.
2. No full date of birth: store the child's **age as at 30 April 2027** only.
3. Before paying, the parent gives tea-roster availability for **Terms 1–2**
   inside the registration flow (no separate email campaign).
4. Everything else (Stripe, class allocation, attendance sync) works as now.
5. Keep a permanent record of how many years each child has attended. No reset
   may remove it.
6. Before the year roll-over, keep a CSV and an SQL backup of the old year's data.

## Recommended design: REG owns the parent journey, TR stays the roster brain

REG shows TR's dates live and stores the parent's answers itself. TR collects
them in its existing daily pull, but only for families who have paid. This
keeps the current pattern (apps pull from REG; REG never writes into another
app), so if TR is down, enrolment still works from cached dates.

```mermaid
sequenceDiagram
    autonumber
    actor P as Parent
    participant REG as student-registration
    participant TR as tea-roster
    participant S as Stripe

    P->>REG: Enter email (/registration/retrieve)
    REG-->>P: Emails magic link (existing flow)
    P->>REG: Open link: Step 1 "Re-enrol for 2027"
    Note over REG: Pre-filled parents + children.<br/>Grade auto-advanced (Grade 2→3),<br/>age = last age + 1, parent confirms
    P->>REG: Step 1 submit (details saved, still pending)
    REG->>TR: GET /api/enrolment/roster-dates?year=2027&terms=1,2
    TR-->>REG: Open Saturdays + remaining capacity (cached in REG 1h)
    REG-->>P: Step 2 "Tea roster": Yes/No per date
    P->>REG: Step 2 submit (all dates answered, at least N "yes")
    Note over REG: Saved to roster_availability<br/>(parent_id, year, date, yes/no)
    REG-->>P: Step 3 review + pay
    P->>S: Checkout (client_reference_id = parent id)
    S-->>REG: Webhook checkout.session.completed (NEW)
    S-->>P: Redirect to success page
    Note over REG: status=completed, classes allocated,<br/>confirmation email lists chosen dates
    TR->>REG: 07:45 daily GET /api/integration/parents?since=
    REG-->>TR: parents[] + availability[] (paid families only)
    Note over TR: Upsert family by registration_parent_id,<br/>record availabilities (source=registration),<br/>run allocator. Duty emails go out as today.
    ATT->>REG: GET /api/integration/changes (unchanged)
```

Why not have REG push answers to TR at payment time? TR has no API or inbound
auth. A family doesn't exist in TR until an admin approves it, and saving a
"yes" there runs AutoAllocator, which can send duty emails at once. A push
would need all of that rebuilt, plus retries across two apps while the parent
is part-way through paying. The pull design avoids it all, and unpaid families
never reach the roster. The cost is a delay of up to a day before
allocation, which doesn't matter for dates in February to June. If "Sync now"
needs to be instant, the TR admin button already exists.

## API calls

| # | Call | Direction / auth | Purpose |
|---|---|---|---|
| 1 | `GET /api/enrolment/roster-dates?year=2027&terms=1,2` (**new, on TR**) | REG→TR, Bearer `TR_ENROLMENT_TOKEN` (new inbound token, `hash_equals`, throttle) | Returns `[{date, term, required_families, allocated, open}]`. Future, not closed dates only. Read-only. |
| 2 | `GET /api/integration/parents?since=` (**extended, on REG**) | TR→REG, existing token | Adds `availability: [{date, response, responded_at}]` and `school_year` per parent. Paid parents only, as now. |
| 3 | `POST /stripe/webhook` (**new, on REG**) | Stripe→REG, signature-verified | Finalises payment even if the browser never returns. |
| 4 | `GET /api/integration/changes` (unchanged) | ATT→REG | No DOB in it today, so the age change has no effect. |

Optional extra (phase 2): `GET /api/enrolment/family-roster?registration_parent_id=`
on TR so REG's confirmation page can show "you're rostered on 14 March".

## Changes by app

### student-registration
- **Re-enrol flow:** turn the update form into a 3-step wizard (Details → Tea
  roster → Review & pay). Auto-advance `day_school_year`, pre-fill everything,
  and show a "Re-enrol for 2027" banner. The new-registration form gets the same
  Steps 2–3.
- **School year:** a `SCHOOL_YEAR=2027` config value, plus a
  `parents.registered_for_year` column, replacing implicit `now()->year`.
- **Age instead of DOB** (decided 2026-11-30: reference date **30 April** of the
  school year; compute for every child with a DOB, then delete the DOB): new columns `children.age_at_april` (int, age on 30 April) and
  `children.age_reference_year` (int). A migration computes them from the
  existing DOB, then **drops `date_of_birth`**, which cuts the PII held.
  Validation becomes `age_at_april >= 4` for the configured year. This also fixes
  today's bug: the minimum age is checked at the submission date, so a child who
  turns 4 in January is rejected in December. Update the admin list, CSV
  export/import and confirmation email to match.
- **New table:** `roster_availability (parent_id, school_year, roster_date,
  response, responded_at)`.
- **TR client:** a cached client with a fallback. If TR is unreachable, show
  the cached dates, or as a last resort let the parent continue and flag them
  for the old email campaign.
- **Years attended (never reset):** new table `enrolments (child_id,
  school_year, day_school_year, allocated_dhamma_class, allocated_sinhala_class,
  paid_at)`, written when a child's payment completes. It is append-only: the
  roll-over never touches it, and deleting a child keeps its history (FK
  restrict, or soft-delete children). "Years attended" = count of rows. The
  admin list, CSV and confirmation email show it. Backfill: a 2026 row for every
  paid child, plus one row per year from `year_of_first_registration` to 2025
  (decision 2026-11-30: count paid years, assume paid every year since first
  registration). Rows before 2026 are flagged `estimated`. Attendance data only
  starts in 2025, so it isn't used.
- **Year roll-over command:** `php artisan school:start-year 2027` replaces the
  raw SQL in `docs/operations.md`. Steps:
  1. **Backup first, abort on failure:** an SQL dump of `parents`, `children`,
     `payments`, `payment_overrides` and `enrolments`, plus the existing admin
     CSV export, written to `storage/app/year-end/2026/` (not web-reachable,
     PII-high). The command prints the paths and row counts and refuses to
     continue if either file is missing or empty. Nightly Backrest copies it
     off-site.
  2. Reset status and clear tokens and last year's allocated classes, without
     touching `enrolments`. Bump `updated_at` so the sync feeds see it.
- **Pricing on update:** if a paid family adds children, charge
  `price(new count) − amount already paid this year` (single $100, family
  $150, 3rd+ free). If that is $0, finalise and allocate straight away.
  Confirm `MULTIPLE_CHILDREN_COST=150` is set in production `.env`.
- **Stripe webhook** with `client_reference_id`. Make `handleSuccess` idempotent.

### tea-roster
- `routes/api.php` + `bootstrap/app.php` api routing, a token middleware, and
  the dates endpoint.
- A **term** on `roster_dates` (set when generating Saturdays), so "Terms 1–2"
  can be queried. 2027 dates and ACT closures must be loaded **before enrolment
  opens**.
- Sync: read `availability[]`. Auto-create or link families by
  `registration_parent_id` (trusted source) instead of queueing them for manual
  approval. Keep the review queue only for ambiguous legacy matches.
- **Annual reset:** today a departed family is deleted outright (a deliberate
  decision, DECISIONS.md and migration `2026_07_19_000004`: fairness is
  per calendar year, so nothing to keep). The trade-off it accepted, "a family
  who re-pays returns through the review queue as new", is exactly the
  friction 2027 re-enrolment hits for every family. **Decision needed:** keep
  deleting but auto-link re-payers by `registration_parent_id` (no review
  queue), or go back to an inactive flag. Either way the 25% guard still needs
  `--force` once each January; the roll-over doc should say so.
- Move the private `availabilityError` rule into a shared service, so REG's
  answers and TR's own form apply the same rule. The same "at least N yes"
  rule is shown to the parent in REG (served by endpoint 1).

### student-attendance
- None. It reads only the student number, names and classes. Classes come from
  `day_school_year`, not age.

## Fix before opening 2027 (found in review)

| App | Issue | Why it matters for 2027 | Status |
|---|---|---|---|
| REG | `redirect('registration.retrieve')` (RegistrationController ~310, ~329): an expired link goes to a 404 | Every returning parent goes through this path | Fixed earlier (uses `route()`) |
| REG | Annual reset SQL doesn't bump `updated_at` | ATT and TR never see last year's families as removed | Fixed: `school:start-year` bumps it |
| REG | A completed family can add children via update with no payment and no class | Free enrolments; null classes in attendance | Fixed a14c554: pays the difference |
| REG | No Stripe webhook or verification; each new checkout overwrites `payment_token` | A parent who pays and closes the tab stays "pending" | Fixed ca68e08: signed webhook + verification |
| REG | `student_number` has no unique index and assignment has no lock | Duplicates when many re-enrol on opening night | Fixed a14c554: unique index + lock |
| REG | The attendance token can read parent contacts | Scope tokens per consumer before adding endpoints | Fixed 3272c4e |
| REG | `/registration/retrieve` says whether an email is registered | Email enumeration | Fixed 3272c4e |
| TR | `rostersDoneInYear` counts future allocations as "done" | Fairness / exemption is wrong once early allocations exist | Fixed TR 746b341 |
| TR | `approve()` can fail on a duplicate `household_ref` | Breaks re-approval after reset | Fixed TR 6b72808 (+ OPS-85) |
| REG | `MINIMUM_CHILD_AGE` unset → age rule silently becomes "born before today" | Minimum age not enforced; check prod `.env` | Prod `.env` has 4; age is now asked directly |
| REG | `handleSuccess` has no transaction: double request → two Payment rows, double emails | Duplicate payments in reports | Fixed ca68e08: locked, recorded once |
| REG | Success URL is the only proof of payment (no Stripe verification) | Anyone holding a success URL can mark a family paid | Fixed ca68e08 |
| REG | CSV import sets student numbers without advancing the tracker | Later registrations can reuse imported numbers | Fixed a14c554 |
| TR | `rostersDoneInYear` counts future allocations (no-shows excluded); docs say "completed" | Allocated-in-May family drops out of campaigns and the random top-up | Fixed TR 746b341 |
| REG | `.env` / `.env.dusk` `ORIENTATION_DAY="7 February 2026"` (shown on success page) | Wrong date for 2027 | Fixed 14b6718: TBD supported; set prod `.env` to the date at deploy (6 February 2027, school email 29 Dec) |
| TR | Closed-dates placeholder text uses 2026 dates | Cosmetic | No longer present |

## Deploying (order matters)

Checked read-only on 26 Dec 2026: production REG is at main `994b383`, TR at `6d53079`. Missing in prod
`.env` (all expected, added at go-live): REG `STRIPE_WEBHOOK_SECRET`, `TEA_ROSTER_URL`,
`TEA_ROSTER_ENROLMENT_TOKEN`; TR `ENROLMENT_API_TOKEN`. REG `ORIENTATION_DAY` still says
"7 February 2026". TR has **no 2027 roster dates yet**: without them the tea-roster step is skipped.

1. Merge in this order: the `league/commonmark` updates (REG #65, ATT #59, TR #60), then TR #59,
   REG #64, ATT #56. Re-run checks on each feature PR after the updates are on main.
2. Fresh backup of the REG database (the date-of-birth drop can't be undone). 2 children have a
   placeholder date of birth in prod: their age is left blank for an admin to fill in.
3. **TR:** upload, `php artisan migrate --force`, add `ENROLMENT_API_TOKEN` (`openssl rand -hex 32`),
   `php artisan optimize:clear`. `ROSTER_MIN_AVAILABLE_DATES` needs no setting (default 3).
4. **TR roster dates for 2027** (Roster dates → Generate Saturdays, once per term; both dates are
   included). The school's own Saturdays (Term 1 from the user on 26 Dec 2026; Term 2 from the
   school's 2027 dates email of 29 Dec 2026, where 1 May is Vesak, no school):
   - Term 1: from 2027-02-13 to 2027-04-10, term 1
   - Term 2: from 2027-05-08 to 2027-07-03, term 2
   Then close Easter Saturday, 27 March 2027 (the school is off), as in 2026. That leaves 8 open
   Saturdays in Term 1 and 9 in Term 2.
5. **REG:** set `ORIENTATION_DAY="6 February 2027"`, `TEA_ROSTER_URL=https://school-tea-roster.slbvc.org`,
   `TEA_ROSTER_ENROLMENT_TOKEN` (the same value as step 3); upload code and `public/build`;
   `php artisan migrate --force`; `php artisan optimize:clear`. Never upload `bootstrap/cache/*.php`,
   never overwrite `.env`.
6. **Stripe dashboard** (at go-live, not before, or Stripe reports failed deliveries): add a webhook
   for `https://student-registration.slbvc.org/stripe/webhook` with events
   `checkout.session.completed` and `checkout.session.async_payment_succeeded`; put its signing
   secret in REG `STRIPE_WEBHOOK_SECRET`, then `optimize:clear`.
7. **ATT:** footer only (#56): upload the views and `public/images/codiphi-logo.png`.
8. Check: open `/registration` and walk a test family to the review step (don't pay); in TR run
   `php artisan registration:sync --dry-run`.

## Risks and alternatives

- **Parents drop out before paying** because of the extra step. Keep it short:
  one screen of about 10–12 Saturdays with yes/no toggles, "select all"
  shortcuts, and a minimum of N "yes" (suggest 3). Allow a "none of these work"
  option that needs a reason and flags the family for admin. A hard block with
  no way out will cost enrolments or produce fake "yes" answers.
- **Ticking "yes" to everything just to get through:** acceptable, since TR
  allocates each family once per year. Show "you'll be rostered on ONE of these"
  so parents understand.
- **Dates change after enrolment** (closures): TR already handles closing a
  date. The family keeps their other "yes" answers.
- **Lighter alternative (if time is short):** keep TR as is, and on the REG
  success page show a button linking straight to TR's signed availability
  link. It's less work, but it is the separate step you wanted to avoid, and
  completion drops.
