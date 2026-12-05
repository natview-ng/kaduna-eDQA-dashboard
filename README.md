# Kaduna eDQA Portal

A web portal for Kaduna State's quarterly **electronic Data Quality Assessment (eDQA)** of health
facilities. It replaces the Looker Studio report "Data Quality Assessment e-tool version 3".

Assessors visit about 2,200 facilities across the state's 23 LGAs every quarter and record their
checks on **ODK Central** or **KoboToolbox**. The portal:

1. **pulls** those submissions from both platforms through one shared pipeline;
2. **validates** every submission before it can count. A submission that fails a check is
   quarantined for an administrator to correct or reject, never guessed at;
3. **computes every score on the server** from the item responses. A score is never taken from
   the form;
4. **publishes** the results on a public, read-only dashboard, every accepted submission as soon as it is pulled, with no login;
5. gives administrators a separate area to run each round: data sources, data issues, rounds,
   the facility list, scoring rules, the implementation plan, exports and the audit log.

> A score that cannot be true never reaches a chart.

---

## What it does

### Public dashboard (no login)

Six pages, showing every accepted submission as soon as it is pulled, open rounds marked
"Round in progress" (D-107; `EDQA_PUBLIC_SHOW_OPEN_ROUND=false` shows closed rounds only):

| Page | Shows |
|---|---|
| **Home** | Average quality score, facilities visited, LGAs covered, the three dimensions, public vs private, quality by quarter, weakest LGAs |
| **Facility view** | Every facility's scores, searchable and sortable, with a detail drawer per facility |
| **LGA view** | The 23 LGAs: dimensions, month by month, overall and band |
| **Monitor** | Coverage per LGA and by facility level, and assessments by source |
| **Visuals** | Month-by-month charts for each dimension |
| **Implementation plan** | Recommended action, owner role, review date and status for each LGA below the threshold |

Every chart has a table with the same figures. Status is never shown by colour alone.
Assessor names, contacts, source IDs and quarantined submissions never reach a public page.

### Admin area (`/login`, administrators only)

| Page | Lets an administrator |
|---|---|
| **Data sources** | See each platform's connection, pull now ("Pull all"), reconcile edits and deletions, run a historical backfill, read the pull history |
| **Data issues** | Correct and reprocess, reject, or bulk-resolve quarantined submissions; decide duplicates between the two platforms; review deletions at source; override flags |
| **Rounds** | Create a round, edit its window, rescore, **close** it (which publishes it) or reopen it. Each action needs a reason. Export the PDF round report |
| **Facility list** | Edit facilities and wards, deactivate a facility, regenerate the facility media file the forms use |
| **Scoring rules** | Draft new bands or item weights, preview what changes, publish (rescores the open rounds) |
| **Implementation plan** | Generate the plan for a round; set each action's owner, contact, notes, review date and status |
| **Audit log** | Every change and sign-in: who, when, old and new values, and the reason |
| **Admin preview** | The public pages as they will look, including the open round, with exports |

### Exports

Queued in the background, with progress, a signed download link that works for 30 minutes,
and an audit entry. Files are deleted after 7 days.

- **CSV or Excel:** state summary, LGA table, facility scores, item responses, data issues,
  pull history, audit log. Excel files carry an "About this file" sheet (filters, rule version,
  rounding, aggregation, sources).
- **Excel only:** the backfill report and the implementation workplan (statuses as a dropdown;
  prints on A4 landscape).
- **PDF:** the round report. A4, charts drawn on the server, every LGA with its band, the plan,
  a data quality note and the method. An open round's report is watermarked
  "DRAFT — round not closed" on every page.
- Personal details (assessor names, device IDs, GPS, plan contacts) are left out unless the
  administrator ticks the option, and that choice is recorded.
- CSV cells can never run as spreadsheet formulas.

### Scoring

```
month score     = items passed / items applicable × 100   (N/A excluded from both)
dimension score = mean of its month scores                 (Availability, Consistency, Validity)
overall score   = mean of the three dimensions
LGA / state     = unweighted mean of facility scores
bands           = Strong ≥ 90 · Acceptable 80–89 · Review 70–79 · Needs action < 70
```

Scores are stored at full precision and rounded only for display. Bands and item weights are
versioned: a closed round keeps the rule version it closed with.

---

## Tech stack

| Layer | |
|---|---|
| Back end | Laravel 13, PHP 8.3, PostgreSQL 16 (`jsonb`, CHECK constraints), Redis queues and cache |
| Front end | Inertia 3, React 19, TypeScript (strict), Tailwind CSS 4, Recharts and hand-built SVG |
| Auth | Laravel Fortify: password login, lockout, new-device alerts; one role, Administrator |
| Files | maatwebsite/excel (CSV, Excel), spatie/laravel-pdf with Browsershot and Chromium (PDF) |
| Audit | spatie/laravel-activitylog |
| Quality | Pest, Larastan (level 6), Pint, Vitest with axe, Playwright, Laravel Pulse |
| Runtime | Docker: one multi-stage `Dockerfile`, Caddy as the web tier, Docker Compose |

---

## Running it locally

### Requirements

- **Docker** (Docker Desktop on Windows or macOS; on Windows, keep the repository inside WSL2 for
  speed)
- **GNU make**

Everything runs inside the containers: you do not need PHP, Composer, Node or PostgreSQL on
your machine.

### First run

```bash
git clone https://github.com/naynie41/kaduna-eDQA-dashboard.git
cd kaduna-eDQA-dashboard
make up
```

`make up` creates `.env` from `.env.example`, builds the images, installs the PHP packages,
generates the app key, starts the stack and runs the migrations.

| Service | URL |
|---|---|
| App | http://localhost:8080 |
| Mail (Mailpit) | http://localhost:8025 |
| Vite dev server | http://localhost:5173 |

### Reference data and an administrator

```bash
make fresh                                   # drop, migrate and seed: 23 LGAs, the 1,070 master-list facilities
docker compose -f compose.dev.yml exec app php artisan edqa:admin:create            # asks for name, email, password
docker compose -f compose.dev.yml exec app php artisan edqa:admin:create --invite   # emails a set-your-password link instead
docker compose -f compose.dev.yml exec app php artisan edqa:admin:create --link     # shows that link here (no mail needed)
docker compose -f compose.dev.yml exec app php artisan edqa:admin:link someone@example.org   # a fresh link for an existing account
```

The command asks questions, so it needs a real terminal: `make artisan` runs without one and fails
here. Locally, invitation emails land in Mailpit at http://localhost:8025.

Then sign in at http://localhost:8080/login. The public dashboard is at http://localhost:8080/.

There is no demo data: no synthetic facilities, rounds or assessments are seeded anywhere. Create a
round in Admin → Rounds, and the data comes from ODK Central and KoboToolbox. A database seeded
before this change still holds the old demo data; remove it with
`make artisan c="edqa:demo:purge --dry-run"`, then without `--dry-run`.

### Connecting ODK Central and KoboToolbox

Put the credentials in `.env` (never commit it):

```
ODK_ENABLED=true
ODK_CENTRAL_URL=   ODK_CENTRAL_EMAIL=   ODK_CENTRAL_PASSWORD=   ODK_PROJECT_ID=   ODK_FORM_ID=
KOBO_ENABLED=true
KOBO_BASE_URL=     KOBO_API_TOKEN=      KOBO_ASSET_UID=
```

```bash
make artisan c="edqa:source:check odk"       # test a connection (read-only)
make artisan c="edqa:pull kobo"              # one pull now (or --all)
make artisan c="edqa:reconcile odk"          # catch edits and deletions made at the source
make artisan c="edqa:backfill kobo"          # load history, resumable, one source at a time
make artisan c="edqa:backfill-report"        # what the history became (md, csv or xlsx)
```

No real platform? Run the local mocks instead:

```bash
make sources-mock-up
make sources-mock-seed n=200
```

### The scheduler

Scheduled pulls (every 10 minutes per source), the nightly reconcile (02:30) and export
clean-up (03:15) are off locally unless you start the scheduler:

```bash
docker compose -f compose.dev.yml --profile scheduler up -d scheduler
```

In staging and production the `scheduler` container always runs, so pulls are automatic: clean
submissions are scored as they arrive, and only the ones with problems wait in Data issues.

### The facility list

The facility master list lives in the repo: `database/data/facilities.csv` (1,070 primary,
public facilities: `code,name,lga,ward,level,ownership`), from the client's
`List of All HFs PHCs and HCs.xlsx`, with the official names of the 1,050 the ODK form's
`matching_review` sheet matched. Each form's facility choices map to those codes:

| File | Source | Choices look like |
|---|---|---|
| `database/data/kobo_facility_refs.csv` | KoboToolbox | `ikara_ikara_197` (LGA, ward, the list's "No.") |
| `database/data/odk_facility_refs.csv` | ODK Central (form 2026010101) | `1086_ikara_primary_health_centre_malam_sambo` (official ID and name); the 20 unmatched keep the old slug |

**Nobody loads them by hand.** On every deploy the `migrate` role runs `edqa:reference:sync`,
which adds new facilities and wards, updates changed ones by code, and reloads a source's
references when its file changed. It is idempotent and audited. Locally, run it yourself:

```bash
make artisan c="edqa:reference:sync"
```

To change the list, edit `database/data/facilities.csv` and deploy. Keep every existing code; a
new facility takes the next free number in its LGA (`KD-ZAR-0050` after `KD-ZAR-0049`). A
facility a form offers also needs its line in that source's `*_facility_refs.csv`.

### Form versions

A submission is read only on a form version listed in `config/edqa_field_maps.php`; any other is
held in Data issues as `UNKNOWN_FORM_VERSION`, showing its version, until a developer maps it.

| Source | Form | Versions |
|---|---|---|
| ODK Central | `eDQA_Checklist_updated_tool_final` (`EDQA_Tool_Updated5.xlsx`) | `2026010101` |
| KoboToolbox | asset `aWHonAjWVohv43zzdrvrRt` | its seven deployments, `vJFgGxS4…` to `vBnJSJRK…` |

When a form changes: get its XLSForm, convert it and regenerate its item rules with
`discovery/kobo_item_rules.py --forms-dir … --version … --name …`, then add the version to the
field maps. In the ODK form a count of `.99` means "cannot be verified" and fails its validity item.

### Everyday commands

```bash
make help          # every target
make sh            # shell in the app container
make logs s=app    # follow a service's logs
make artisan c="…" # run an artisan command
make down          # stop the stack (data is kept)
```

---

## Tests

```bash
make check         # Pint, Larastan, and the Pest suite against PostgreSQL (must be green)
make test          # the Pest suite only, in parallel
make test-slow     # performance tests: rescore time, server p95, a 10,000-row export
make pdf           # PDF smoke test and PDF tests in the worker container (Chromium, pdftotext)
make e2e           # Playwright against the running stack
make e2e-round     # a whole round, keyboard first, on its own database against both mocks
make size          # bundle budget for the public Home page
make npm c="run test"   # Vitest component tests (with axe accessibility checks)
```

Tests always run on PostgreSQL, never SQLite.

---

## Deployment

The same images run in development, CI, staging and production. Build them with:

```bash
make prod-build    # app (PHP-FPM), worker (adds Chromium for PDFs), web (Caddy)
```

| Image | Runs |
|---|---|
| `app` | the web application, the default queue workers, the scheduler and migrations |
| `worker` | the exports queue (CSV, Excel, PDF), with Chromium, fonts and pdftotext |
| `web` | Caddy, serving the built front end and proxying to `app` |

Containers are stateless: persistent files live under `storage/app`, logs go to stderr, and
migrations run only in the `migrate` role. After a deploy, check PDF rendering with
`php artisan edqa:pdf-smoke` in the exports worker.

On natview's VM, staging and production each run [`compose.prod.yml`](compose.prod.yml) as their own
stack, behind one front Caddy that terminates TLS. A push to the `staging` or `prod` branch builds
the images and moves that environment's tag in the registry
([`.github/workflows/deploy.yml`](.github/workflows/deploy.yml)); the VM notices within a few
minutes, runs the migrations, starts the release, checks `/up` and rolls back if it fails. A manual
run of the workflow with an older `sha-<commit>` tag rolls back. The VM itself is set up by
natview-ng/ansible (`roles/app_compose`).
### Production commands

On the server, from the stack folder (`cd /opt/edqa`). Commands that ask questions need a real
terminal: never add `-T`, and don't run them from a script. Every account change is in the audit log.

**Administrator accounts** (keep three or fewer, one per person, never shared):

```bash
# Create an account and show a one-time link for the person to set their own password.
# No email needed: send the link privately (not in a group chat, not with the email address).
# It works once and expires after 60 minutes.
docker compose run --rm artisan edqa:admin:create --link

# The same, but email the link (needs MAIL_* set on the server).
docker compose run --rm artisan edqa:admin:create --invite

# A fresh link for an existing account: an expired link, or a forgotten password with no email.
# Earlier links stop working; the current password works until the new link is used.
docker compose run --rm artisan edqa:admin:link someone@example.org

# Unlock an account locked by failed sign-ins (needed after 20 failures).
docker compose run --rm artisan edqa:admin:unlock someone@example.org

# Switch off the account of someone who has left (ends their sessions).
docker compose run --rm artisan edqa:admin:disable someone@example.org
```

`edqa:admin:create` on its own asks for the password instead; avoid it, so nobody but the person
knows their password.

**Sources and submissions** (pulls run by themselves every 10 minutes; these are for checking):

```bash
docker compose exec app php artisan edqa:source:check --all     # can each source be reached? form versions mapped?
docker compose exec app php artisan edqa:source:check odk       # one source
docker compose exec app php artisan edqa:pull odk               # pull now instead of waiting (odk or kobo, or --all)
docker compose exec app php artisan edqa:pull kobo --dry-run    # fetch and check, write nothing
docker compose exec app php artisan edqa:reconcile odk          # pick up edits and deletions now (runs nightly anyway)
docker compose exec app php artisan edqa:backfill odk --survey  # count historical submissions per quarter; writes nothing
docker compose exec app php artisan edqa:backfill odk           # load the history (resumable)
```

**Figures and reference data:**

```bash
docker compose exec app php artisan edqa:report:summary --round=2026Q3   # a round's figures in the terminal
docker compose exec app php artisan edqa:rescore --all-open --reason="…" # rescore open rounds after a rule change
docker compose run --rm artisan edqa:reference:sync                       # reload LGAs, facilities, facility refs
                                                                          # (runs on every deploy anyway)
docker compose run --rm artisan edqa:demo:purge --dry-run                 # any demo data left (synthetic facilities,
docker compose run --rm artisan edqa:demo:purge                           # mock submissions)? remove it; real data stays
```

**Health and troubleshooting:**

```bash
docker compose ps                                     # every container up?
docker compose logs -f --tail=100 app                 # follow a service's logs (app, scheduler, worker-default, …)
docker compose exec app php artisan schedule:list     # what runs when
docker compose exec app php artisan queue:failed      # jobs that failed
docker compose exec app php artisan queue:retry all   # run them again
docker compose exec worker-exports php artisan edqa:pdf-smoke   # PDF rendering works?
```

---

## Project layout

```
app/Domain/        Ingestion (sources, normalisers, parser), Validation (rules, quarantine),
                   Scoring, Reporting (aggregators), Round, Facility, Plan, Export, Assessment
app/Http/          Public and admin controllers, requests, resources
resources/js/      Inertia + React + TypeScript pages and components
resources/views/   Blade views for the PDF round report
config/edqa*.php   Scoring, validation, sources, field maps, exports, PDF
database/          Migrations (with CHECK constraints), seeders, factories
tests/             Pest (Arch, Unit, Feature), Vitest (components), Playwright (e2e)
docker/            Entrypoint, PHP, Caddy and Postgres config, source mocks
```

## Support

```bash
testermangang247@gmail.com
```

