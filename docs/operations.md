# Operations

Working SQL/PHP snippets for day-to-day administration of the registration
database. These were previously inlined in the README; they live here so the
README stays focused on setup.

> **Run queries through a known-safe path.** Use `make mysql DB=laravel_db`
> (dev) to open a client, or run read-only reports against a copy. The
> destructive queries below (year reset, deletes) should only ever run against
> the production `parents` / `children` tables after a backup.

## Year-end roll-over (start of a new school year)

Two commands replace the old reset. **Do not run the raw SQL reset that used
to be here** (`UPDATE parents SET registration_status = 'pending'` and the
token clear-outs). It is the reason for this change:

- it took no backup, so a bad run could not be undone from the app;
- it did not bump `updated_at`, so the attendance and tea-roster feeds never
  saw last year's families as removed, and their rosters kept them;
- it did not clear last year's classes;
- it kept no history, so "years attended" could not be counted.

### Once: back-fill the enrolment history

Before the first roll-over, seed the years-attended history from payments and
each child's first registration year:

```bash
php artisan enrolments:backfill --dry-run   # prints the table, writes nothing
php artisan enrolments:backfill             # writes it
```

For each child (removed ones included) it writes:

- an **actual** row for the current school year if the family is paid now;
- an **actual** row for each earlier year with a payment, from first registration;
- an **estimated** row for every other year from first registration to last year
  (the school's decision: families paid every year once registered).

Existing actual rows are never changed, and running it again writes nothing new.

### Each year: start the new school year

```bash
php artisan school:start-year 2027 --dry-run   # the plan and counts, no backup, no change
php artisan school:start-year 2027             # asks to confirm, backs up, then resets
```

The year must be the one after the current year, and the command refuses to run
until `enrolments:backfill` has written rows for the current year. With
`--force` it skips the confirmation (for scripted runs).

What a real run does, in order:

1. Refuses unless the year is current + 1 and history exists for the current year.
2. Prints the plan: families to reset, allocations to clear, and the rows kept.
3. Asks to confirm (unless `--force`). Declining backs up nothing and changes nothing.
4. **Backs up first.** If any backup step fails, or a file is missing or empty,
   it stops and changes nothing.
5. In one transaction: every family goes to `pending` with its payment, update
   and expiry tokens cleared; every non-removed child's class allocations are
   cleared; `updated_at` is set on both, so the feeds report the removals; the
   school year is stored as the new year.
6. Prints a summary. Tea-roster and student-attendance pick the reset up at their
   next sync.

`enrolments` and `payments` are never changed by a roll-over.

### Where the backups go

`storage/app/year-end/<year being ended>/`, for example `storage/app/year-end/2026/`:

- `<database>-<YYYYmmdd-HHMMSS>.sql`: a `mysqldump` of `parents`, `children`,
  `payments`, `payment_overrides` (if present), `enrolments`, `settings` and
  `student_number_trackers`;
- `families-<YYYYmmdd-HHMMSS>.csv`: the same file as **Export CSV** in the admin.

The directory is 0700 and the files are 0600. Both are personal data (children's
medical details included), and `storage/` is not web-served. Make sure the
directory is in your off-site backup; this command does not copy it anywhere.
The `mysqldump` binary comes from `MYSQLDUMP_PATH` in `.env` (default `mysqldump`).

### Restoring from the SQL dump

The dump contains only the tables listed above, and it drops and recreates
them. Restore it while the app is not in use:

```bash
php artisan down
mysql -u <user> -p <database> < storage/app/year-end/2026/<database>-<stamp>.sql
php artisan up
```

After a restore, `parents`, `children`, `payments` and `enrolments` are exactly as
they were when the backup was taken. Anything entered after that moment is lost,
and the school year goes back to the one stored in the backup. Check
`php artisan tinker` → `App\Support\SchoolYear::current()` afterwards. The
CSV is for reading and for the school's records, not for restoring.

## Counts & payment reconciliation

Count paid children:

```php
DB::table('children')
    ->join('parents', 'parent_id', 'parents.id')
    ->where('parents.registration_status', '=', 'completed')
    ->count();
```

Count total payments:

```php
\App\Models\Payment::all()->count();
```

```sql
SELECT COUNT(*) FROM payments;
```

## Reports

Paid students:

```sql
SELECT c.student_number, c.first_name, c.last_name, p.registration_status
FROM children c, parents p
WHERE c.parent_id = p.id
  AND p.registration_status = "completed"
ORDER BY c.student_number;
```

Export student list (core data):

```sql
SELECT c.student_number, c.first_name, c.last_name, c.gender, c.day_school_year,
       c.dhamma_class, c.sinhala_class, p.parent1_email, p.parent2_email
FROM children c, parents p
WHERE c.parent_id = p.id
ORDER BY c.student_number;
```

Unregistered parents:

```sql
SELECT `parent1_first_name`, `parent1_last_name`
FROM parents
WHERE `registration_status` != 'completed'
ORDER BY `parent1_first_name`;
```

WhatsApp contact list:

```sql
SELECT c.student_number, `parent1_first_name`, `parent1_last_name`, `parent1_email`,
       `parent1_phone`, `parent2_first_name`, `parent2_last_name`, `parent2_email`,
       `parent2_phone`, `registration_status`
FROM children c, parents p
WHERE c.parent_id = p.id
ORDER BY c.student_number;
```

Registered parents' emails (most recent first):

```sql
SELECT `updated_at`, `parent1_first_name`, `parent1_last_name`, `parent1_email`,
       `parent2_first_name`, `parent2_last_name`, `parent2_email`
FROM parents
WHERE `registration_status` = 'completed'
ORDER BY `parents`.`updated_at` DESC;
```

Input for student attendance:

```sql
SELECT c.student_number, c.first_name, c.last_name, p.registration_status
FROM children c, parents p
WHERE c.parent_id = p.id
ORDER BY c.student_number;
```

Export for ACL CLS Grant Program Form:

```sql
SELECT c.student_number, c.last_name, c.first_name, c.gender, c.date_of_birth,
       c.`residency_status`, c.`day_school_name`, c.`day_school_year`
FROM children c, parents p
WHERE c.parent_id = p.id
  AND p.registration_status = "completed"
ORDER BY c.student_number;
```

## Create an admin user

```php
php artisan tinker
\App\Models\User::create([
    'name' => 'Admin User',
    'email' => 'enter email',
    'password' => bcrypt('enter password'),
]);
```

## Post-deploy

```bash
php artisan optimize
```

> If you ever see tests or the app reading a stale/wrong database or config,
> clear the compiled caches: `php artisan optimize:clear` (or delete
> `bootstrap/cache/{config,routes-v7,events,packages,services}.php`). A stale
> `bootstrap/cache/config.php` overrides `.env` entirely. See
> [security.md](security.md) and the test-database guard rail in `phpunit.xml`.
