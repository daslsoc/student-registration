# School systems: how they fit together

The Dhamma and Sinhala Language School of Canberra runs three Laravel apps on
DreamHost (shell user `dh_kbm5sf`). **student-registration is the source of
truth**: the other two copy what they need from it and never write back.

| App | URL | Who uses it | Holds |
|---|---|---|---|
| student-registration | https://student-registration.slbvc.org | Parents (no account), committee admins | Families, children (medical, allergies), payments, class allocation, years attended |
| student-attendance | https://student-attendance.slbvc.org | Teachers, admins | Student number + name, class, weekly rolls, book distribution |
| tea-roster | https://school-tea-roster.slbvc.org | Parents (no account), roster admins | Guardian names / email / phone, roster Saturdays, availability, duties |

Inventory and security status: `estate/inventory/systems.toml` (ids
`student-registration`, `student-attendance`, `tea-roster`). Per-app details:
each repo's README and `docs/`.

## 1. Who connects, how they get in, and the controls

```mermaid
flowchart LR
    subgraph People
        PA([Parent])
        AD([Committee admin])
        TE([Teacher])
        RA([Roster admin])
    end

    subgraph REG[student-registration]
        R1[Registration form<br/>throttle 10/min]
        R2[Retrieve: email me a link<br/>throttle 5/min]
        R3[Update / re-enrol form<br/>64-char token, 4 h expiry]
        R4[Admin pages<br/>password login, throttled,<br/>active-user check, permission atoms]
        R5[(MySQL: families, children,<br/>payments, enrolments)]
    end

    subgraph ATT[student-attendance]
        A1[Magic-link login<br/>emailed, single use]
        A2[Rolls, reports,<br/>book distribution]
    end

    subgraph TR[tea-roster]
        T1[Availability: email me a link<br/>signed URL, 7-day expiry,<br/>same answer whether or not on file]
        T2[Admin pages<br/>password login]
        T3[SMS replies webhook<br/>shared secret]
    end

    ST[[Stripe Checkout]]
    CS[[ClickSend SMS]]
    MAIL[[Email]]

    PA --> R1 --> ST
    PA --> R2 -. link by email .-> MAIL -.-> R3 --> ST
    ST -- redirect back with<br/>one-time payment token --> R5
    AD --> R4
    TE --> A1 --> A2
    RA --> T2
    PA --> T1
    PA -- SMS reply --> CS --> T3
```

Controls in place today:
- **Parents never have passwords.** Identity = owning the email address. Links
  are random tokens (registration) or Laravel signed URLs (tea-roster) with
  expiry, and the request pages are rate-limited.
- **Staff logins** are throttled. Registration also checks that the admin
  account is active on every request, and each page needs a permission.
- **Payments:** card details only ever go to Stripe. The amount is recalculated
  on the server, never taken from the browser.
- **Cloudflare (planned, see section 5):** WAF rules, login challenge outside
  AU/LK, rate limit on login POSTs.

Known gaps being fixed (`docs/2027-enrolment-proposal.md`, "Fix before
opening"): no Stripe webhook (payment is trusted from the browser redirect),
API tokens not scoped per consumer, and the retrieve page revealing whether an
email is registered.

## 2. How the apps talk to each other

Only one direction: attendance and tea-roster **pull** from registration over
HTTPS with a Bearer token (`hash_equals`, throttle 60/min). Registration never
calls them, so if one of them is down, enrolment still works.

```mermaid
flowchart LR
    REG[(student-registration<br/>source of truth)]
    ATT[student-attendance]
    TR[tea-roster]

    ATT -- "every 5 min (cron) or Sync now<br/>GET /api/integration/changes?since=" --> REG
    REG -- "school_year, students[student_number, names,<br/>allocated classes], removed[student_number]" --> ATT

    TR -- "daily 07:45 or Sync now<br/>GET /api/integration/parents?since=" --> REG
    REG -- "school_year, parents[registration_parent_id,<br/>guardians: name, email, phone], removed[ids]" --> TR
```

- **What is shared:** attendance gets no contact, date-of-birth or medical data.
  Tea-roster gets guardian contacts only. Only **paid** families are sent; a
  family that is no longer paid appears in `removed`.
- **`since`** is the newest `updated_at` the consumer has seen. A change only
  reaches the other apps if it moves the row's `updated_at`, which is why the
  year roll-over must be done with `school:start-year`, never with raw SQL.
- **On a removal**, attendance drops the student's class enrolments and
  tea-roster deletes the family and its duties. Tea-roster refuses a sync that
  would delete more than 25% of families, except when `school_year` has gone
  up (the annual reset).
- **Tokens:** `INTEGRATION_API_TOKEN` (attendance) and
  `INTEGRATION_API_TOKEN_TEA_ROSTER` in registration's `.env`. Each consumer has
  `REGISTRATION_API_URL` + `REGISTRATION_API_TOKEN`.

## 3. A family's year

```mermaid
sequenceDiagram
    autonumber
    actor P as Parent
    participant REG as student-registration
    participant S as Stripe
    participant ATT as student-attendance
    participant TR as tea-roster

    P->>REG: Register (new) or re-enrol via emailed link
    REG->>S: Checkout ($100 one child, $150 two or more)
    S-->>REG: Redirect back: paid
    Note over REG: Status completed, classes allocated by grade,<br/>enrolment row for the school year (years attended),<br/>confirmation + WhatsApp emails
    ATT->>REG: Next sync (within 5 min)
    Note over ATT: Students added to Class A–E rolls
    TR->>REG: Next 07:45 sync
    Note over TR: Family added or linked automatically
    TR-->>P: Email: give availability for roster Saturdays
    P->>TR: Yes/No per date
    Note over TR: Allocated fairly (one duty each before repeats),<br/>reminders 10 days out
```

Planned for 2027 (proposal, not built yet): the tea-roster dates step moves
inside registration, before payment. See `docs/2027-enrolment-proposal.md`.

## 4. The school year and the yearly roll-over

There is one **school year** setting, held in registration (`settings` table,
key `school_year`; set by the roll-over command). Screens and emails show it
instead of the calendar year, so enrolment can open in December for the next
year. Tea-roster counts duties by the **year of the roster date**, not today's
date. Nothing in any app runs automatically on 1 January.

Each year, after the last class:

```mermaid
flowchart TD
    A["php artisan enrolments:backfill<br/>(first time only: records years attended<br/>for everyone up to now)"] --> B
    B["php artisan school:start-year 2027 --dry-run<br/>check the counts"] --> C
    C["php artisan school:start-year 2027"] --> D{Backup OK?<br/>SQL + CSV in<br/>storage/app/year-end/2026/}
    D -- no --> X[Stops. Nothing changed]
    D -- yes --> E["All families → unpaid, tokens and last year's<br/>classes cleared, updated_at bumped,<br/>school_year = 2027.<br/>Enrolment history and payments untouched"]
    E --> F[Attendance: next sync<br/>removes last year's students]
    E --> G[Tea-roster: next 07:45 sync sees 2026→2027,<br/>removes families without the 25% guard stopping it]
    E --> H[Parents re-enrol → paid →<br/>flow back into both apps]
```

Before opening enrolment, also:
- tea-roster: generate the new year's Saturdays and paste the ACT closures
  (admin → Roster dates).
- registration `.env`: `ORIENTATION_DAY`, and check `MINIMUM_CHILD_AGE`,
  `SINGLE_CHILD_COST=100`, `MULTIPLE_CHILDREN_COST=150`.

Step-by-step commands, backups and restore: registration `docs/operations.md`.

## 5. Cloudflare (planned)

`slbvc.org` DNS is at GoDaddy. To put the three apps behind Cloudflare, the
`slbvc.org` zone is added to the CodiPhi Cloudflare account, the GoDaddy
nameservers are switched to Cloudflare's, and the hosts are added to the
estate-wide rules (`estate/inventory/wordpress-blocklist.toml`, `[cloudflare]`,
applied by `monitoring-platform/bin/cf-blocklist.py`). Must stay reachable
without a challenge: `/api/integration/*` (server-to-server), tea-roster
`/sms/inbound` (ClickSend), the Stripe return URL, and the future Stripe webhook.
