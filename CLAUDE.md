# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Hot tub controller system with a PHP backend API, SvelteKit frontend, and ESP32 temperature sensor. Controls real hardware (heater, pump, ionizer) through the `iot-api` relay into Home Assistant, and monitors temperature via ESP32 with DS18B20 probes.

## Hardware Control Path

Actuation does **not** go through IFTTT any more (retired 2026-07):

```
this backend (HeaterControlService -> IotApiClient)
  -> POST https://misuse.org/iot/api/v1/device/{slug}     (~/dev/iot-api, same cPanel host)
  -> POST https://t480-server.<tailnet>.ts.net/...         (Tailscale Funnel)
  -> Home Assistant on t480-server (~/dev/home-assistant)
  -> config/packages/hottub_controls.yaml scripts
  -> Tuya switch.hot_tub_controller_switch_1..4
```

Slugs are mapped from the legacy event names in `IotApiClient::EVENT_MAP`
(`hot-tub-heat-on` -> device `hot-tub-heater`, body `{"power":"on"}`).

**A 200 from this backend means "HA accepted the request", not "the hardware moved."**
HA dispatches these via `script.turn_on`, which is fire-and-forget. On 2026-08-10 a
re-pairing of the Tuya controller in Smart Life silently emptied the Tuya scenes that HA
used to call, and every layer here returned 200 for a full day while the tub did nothing.
HA now sequences the switches itself and verifies each one, raising a
`persistent_notification` on mismatch — so when hardware misbehaves, **look in Home
Assistant, not just in these logs**. The heat-to-target stall detection in
`TargetTemperatureService` is this side's independent check and is what actually caught it.

## Project Structure

```
backend/           # PHP API (PHPUnit tests)
frontend/          # SvelteKit + TypeScript + Tailwind (Vitest unit tests, Playwright E2E)
esp32/             # ESP32 firmware (PlatformIO, Unity tests)
scripts/           # Test and build automation scripts
```

## Running Tests

### Unified Test Script (REQUIRED)

**Always use the unified test script to run tests.** It handles environment setup, port cleanup, and configuration automatically. **Claude Code must always use `./scripts/test.sh` (not manual commands like `npm run test:e2e` or `php vendor/bin/phpunit`) to run tests, especially E2E tests which require backend setup.**

```bash
./scripts/test.sh              # Run ALL tests (setup + backend + frontend + esp32 + e2e)
./scripts/test.sh e2e          # Run only E2E tests
./scripts/test.sh backend      # Run only backend tests
./scripts/test.sh frontend     # Run only frontend unit tests
./scripts/test.sh esp32        # Run only ESP32 tests
./scripts/test.sh status       # Check if environment is ready for testing
./scripts/test.sh setup        # Configure environment for testing
./scripts/test.sh cleanup      # Kill leftover processes on ports 8080/5173
```

**What the script does automatically:**
1. Copies `backend/config/env.testing` → `backend/.env` (configures `JWT_SECRET`, `EXTERNAL_API_MODE=stub`)
2. Kills leftover processes on test ports (8080, 5173)
3. Runs the requested test suite(s)
4. Cleans up after tests complete

**Common issues the script prevents:**
- `JWT_SECRET` empty → "Key material must not be empty" error
- `EXTERNAL_API_MODE=live` → Tests hit real external APIs
- Port 8080/5173 in use → Playwright can't start servers

### Pre-Deploy Testing Checklist

**Before pushing to production (see Git Workflow — a green suite is the only gate):**

```bash
./scripts/test.sh              # Runs all test suites
```

This runs:
- Backend PHPUnit tests (685 tests)
- Frontend Vitest unit tests (150 tests)
- ESP32 Unity native tests (58 tests)
- Playwright E2E tests (104 tests)

### Manual Test Commands (Reference Only)

If you need to run tests manually (not recommended), here are the individual commands:

**Backend (PHP):**
```bash
cd backend
php vendor/bin/phpunit                  # Run tests (requires .env configured)
php vendor/bin/phpunit --filter=testName  # Run single test
```

**Frontend (SvelteKit):**
```bash
cd frontend
npm run test             # Run Vitest unit tests
npm run test:watch       # Unit tests in watch mode
npm run test:e2e         # Run Playwright E2E tests (requires backend .env configured)
npm run test:e2e:ui      # E2E tests with interactive UI
```

**ESP32 (PlatformIO):**
```bash
cd esp32
pio test -e native              # Run native unit tests (runs on host machine)
pio test                        # Run embedded unit tests (requires device)
pio test -e hardware_test       # Run ALL tests including hardware integration
```

### E2E Test Details

Playwright tests in `frontend/e2e/` test frontend-backend integration:
- Auto-starts PHP backend on port 8080
- Auto-starts Vite frontend on port 5174
- Frontend served at `/tub` base path
- Tests run against Chromium by default

**Test data setup:**
- `global-setup.ts` creates ESP32 test data and resets heat-target settings
- `global-teardown.ts` cleans up test user accounts

### Test Artifact Cleanup

Tests create artifacts that are automatically cleaned up:

**E2E Tests (Users):**
- `global-setup.ts` cleans stale test users BEFORE tests run
- `global-teardown.ts` cleans test users AFTER tests run
- Patterns cleaned: `testuser_*`, `deletetest_*`, `basic_e2e_test`, `testuser_heat_settings_*`

**PHPUnit Tests (Healthchecks):**
- Each test's `tearDown()` deletes checks it created
- Patterns cleaned: `poc-test-*`, `live-test-*`, `workflow-test-*`, `channel-test-*`

## Build Commands

### Backend
```bash
cd backend
php -S localhost:8080 -t public         # Start dev server
```

### Frontend
```bash
cd frontend
npm run dev              # Start dev server (port 5173)
npm run build            # Production build
npm run check            # TypeScript/Svelte type checking
```

### ESP32
```bash
cd esp32
pio run                          # Build firmware
pio run -t upload                # Build and upload to device
pio device monitor               # Serial monitor
```

**ESP32 Configuration:**
The ESP32 uses build-time secrets injection via `load_env.py`. Create `esp32/.env`:
```bash
WIFI_SSID=your-wifi-name
WIFI_PASSWORD=your-wifi-password
API_ENDPOINT=http://your-server/backend/public/api/esp32/temperature
ESP32_API_KEY=your-api-key
```

**ESP32 Remote Access:**
- **Telnet debugger**: `telnet <esp32-ip> 23` - commands: `diag`, `read`, `info`, `scan`
- **HTTP OTA updates**: Automatic via API response; deploy new firmware by updating `backend/storage/firmware/`

## Architecture

### Backend
- **Entry point**: `public/index.php` - Router setup and dependency wiring
- **Routing**: `src/Routing/Router.php` - Simple router with `{param}` pattern support
- **Controllers**:
  - `EquipmentController` - Heater/pump control via the device-control client, tracks equipment state
  - `ScheduleController` - Scheduled job management via crontab
  - `AuthController` - JWT-based authentication
  - `UserController` - User management (admin only)
  - `HeatTargetSettingsController` - Global heat-to-target settings (admin only)
  - `MaintenanceController` - Log rotation endpoint for cron
  - `TemperatureController` - Temperature readings from ESP32
  - `Esp32TemperatureController` - Receives temperature data from ESP32
  - `Esp32SensorConfigController` - Sensor role assignment and calibration
  - `DashboardController` - `GET /api/dashboard`: everything the UI shows in one snapshot
    (each section is the body of the endpoint it mirrors; one failing section becomes
    `{error}` without taking the others down), plus `refresh.afterSeconds`
- **Services**:
  - `EnvLoader` - File-based `.env` configuration loading
  - `CronSchedulingService` - **Centralized cron scheduling with correct timezone handling** (see DRY Principles)
  - `SchedulerService` - Creates/lists/cancels cron jobs with Healthchecks.io monitoring
  - `TargetTemperatureService` - Heat-to-target feature with automatic cron-based temperature checks, ETA computation
  - `HeatTargetSettingsService` - Stores global heat-to-target enabled/target_temp/dynamic mode settings
  - `DynamicTargetCalculator` - Piecewise linear interpolation for ambient-adjusted water target temperatures
  - `AuthService` - JWT issuance + **DB-backed token validation** (subject must exist as a user and claimed role must match the stored role — see Authentication & Roles)
  - `AuthMiddleware` - Authorization guards: `requireAuth` / `requireAdmin` / `requireWrite`
  - `JsonUserRepository` / `UserRepositoryFactory` - User store; factory self-heals system accounts (`cron-system`) on boot
  - `EquipmentStatusService` - Tracks heater/pump on/off state in JSON file
  - `RequestLogger` - API request logging in JSON Lines format
  - `LogRotationService` - Compresses and deletes old log files
  - `CrontabBackupService` - Timestamped backups before crontab modifications
  - `MaintenanceCronService` - Sets up monthly log rotation cron job
  - `TimeConverter` - Timezone conversion between UTC, client offset, and system timezone
  - `Esp32TemperatureService` - Stores ESP32 temperature readings
  - `Esp32SensorConfigService` - Manages sensor roles and calibration offsets
  - `Esp32CalibratedTemperatureService` - Applies calibration to raw ESP32 readings
  - `Esp32FirmwareService` - Manages firmware versions for HTTP OTA updates
  - `Esp32ThinHandler` - Lightweight handler for ESP32 API (bypasses full framework). Stores
    each reading with `received_at` and the `interval_seconds` it told the device to use
  - `RefreshScheduleCalculator` - Picks how long the UI waits before its next dashboard
    refresh: just after the ESP32's projected next report (last arrival + the interval the
    device was last *told*), capped at 60 s heating / 600 s idle, and pulled in to 60 s after
    an imminent scheduled job. The UI is paced by the backend the same way the ESP32 is
- **Device Control Client**: `IftttClientInterface` is the (now historically-named)
  seam for all hardware actuation. **IFTTT was retired in the 2026-07 cutover** —
  `public/index.php` wires `IotApiClientFactory`, not `IftttClientFactory`:
  - `IotApiClient` - **the live implementation.** Translates the legacy IFTTT event
    names in its `EVENT_MAP` to iot-api's REST surface and POSTs to
    `{API_BASE_URL}/api/v1/device/{slug}`. See "Hardware Control Path" below.
  - `IftttClient` - the superseded IFTTT webhook client, kept only as a rollback
    target (swap the factory back in `index.php`). Not used in production.
  - `StubHttpClient` / `StubJsonHttpClient` - Simulate calls (safe for testing)
  - `CurlHttpClient` / `CurlJsonHttpClient` - Make real network calls
- **Factory**: `IotApiClientFactory` - Creates client based on EXTERNAL_API_MODE
- **Healthchecks.io Client**: Optional monitoring integration:
  - `HealthchecksClient` - Real API calls to Healthchecks.io
  - `NullHealthchecksClient` - No-op client (stub mode or no API key)
- **Factory**: `HealthchecksClientFactory` - Creates client based on EXTERNAL_API_MODE

### Authentication & Roles

**DB-backed token validation.** JWTs are validated against the user store, not just the
signature. `AuthService::validateToken()` requires the token's `sub` to resolve to an
existing user **and** the claimed `role` to equal that user's current stored role —
otherwise 401. Consequences:
- **Revoke a token by deleting/renaming its user or changing its role.** The user store is
  the source of truth; there is no separate denylist. This also rejects tokens that were
  minted out-of-band for a subject the backend was never told about.
- Mint a long-lived token with `php backend/bin/mint-jwt.php --sub <name> --role <role> --years <n>`.
  The subject must already exist as a user with that role, or the token is rejected.

**Roles** (`JsonUserRepository::VALID_ROLES`): `admin`, `user`, `basic`, `readonly`.
- `admin` — full access including user management and global settings.
- `user` — full hardware/scheduling control, but no admin-only endpoints.
- `basic` — **a write role**: simplified UI, but can still control hardware. NOT read-only.
- `readonly` — read (GET) only; blocked from every mutation. Used by integrations like
  Home Assistant.

**Authorization guards** (`AuthMiddleware`): `requireAuth` (any valid token), `requireAdmin`
(role `admin`), and `requireWrite` (role ∈ admin/user/basic — `readonly` → 403) on every
mutating route. A global guard in `index.php` additionally 403s any non-GET request from a
`readonly` token (defense-in-depth).

**System accounts.** Non-human identities (the cron runner uses `sub=cron-system`,
`role=admin`) are real user rows with password login disabled (`createSystemAccount` stores
a sentinel hash). `UserRepositoryFactory` self-heals `cron-system` on every boot, so
deploying DB-backed validation never breaks cron and needs no manual provisioning. Revoke a
system identity by rotating its token (e.g. `bin/generate-cron-jwt.php`), not by deleting
the self-healing row.

### Frontend
- **Framework**: SvelteKit with Svelte 5 runes (`$state`, `$effect`)
- **Styling**: Tailwind CSS v4
- **API client**: `src/lib/api.ts` - Typed wrapper for all backend endpoints
- **Auth**: `src/lib/stores/auth.svelte.ts` - Reactive auth state with httpOnly cookie support
- **Data refresh**: in v2, **all dashboard data comes from `stores/dashboard.svelte.ts`**,
  which fetches `GET /api/dashboard` and follows the backend's `refresh.afterSeconds`. Its
  timer only fetches while the page is visible; returning to the page (visibilitychange,
  back/forward-cache `pageshow`, focus, `online`) fetches at once if a refresh fell due —
  mobile browsers freeze background timers and don't re-run `onMount` on a resumed tab.
  Don't add per-component `onMount` fetches or `setInterval` polls for dashboard data;
  after a mutation call `refreshAll({ source: 'action' })`.
- **Stores**:
  - `dashboard.svelte.ts` - Owner of dashboard data (temperatures, jobs, heat-to-target ETA)
    and refresh timing; hands the health section to the two stores below
  - `auth.svelte.ts` - Authentication state with role-based access
  - `equipmentStatus.svelte.ts` - Equipment on/off state with auto-refresh
  - `heatTargetSettings.svelte.ts` - Global heat-to-target settings from server
- **Components**:
  - `CompactControlButton.svelte` - Equipment control buttons with active glow state
  - `RefreshIndicator.svelte` - v2 header "Updated N ago" + refresh-all button; tooltip gives
    the next refresh and why; amber on its own row once refreshes keep failing
  - `EquipmentStatusBar.svelte` - v1 only: equipment-status age and refresh button
  - `SchedulePanel.svelte` - Scheduled jobs list with auto-refresh
  - `QuickSchedulePanel.svelte` - Quick scheduling UI
  - `TemperaturePanel.svelte` - Water/ambient temperature display (ESP32 only), rendered
    from the dashboard store; its refresh button refreshes everything
  - `SettingsPanel.svelte` - User settings and admin heat-target configuration
  - `SensorConfigPanel.svelte` - ESP32 sensor role/calibration configuration (admin only)

### API Endpoints

Auth levels (see Authentication & Roles): **public** (none) · **auth** (any valid token) ·
**write** (admin/user/basic — `readonly` is blocked) · **admin** (admin only).

- `GET /api/health` - Health check with equipment status and heat-target settings (public)
- `GET /api/dashboard` - One snapshot for the UI: `health`, `temperatures`, `schedule`,
  `heatTarget` (null when heat-to-target is off), plus `refresh: {afterSeconds, reason}` (auth)
- `POST /api/auth/login` - Login (sets httpOnly cookie)
- `POST /api/auth/logout` - Logout (clears cookie)
- `GET /api/auth/me` - Get current user info
- `POST /api/equipment/heater/on` - Fires event `hot-tub-heat-on` → HA `script.hot_tub_heater_on` (write)
- `POST /api/equipment/heater/off` - Fires event `hot-tub-heat-off` → HA `script.hot_tub_heater_off` (write)
- `POST /api/equipment/pump/run` - Fires event `cycle_hot_tub_ionizer` → HA `script.hot_tub_cycle_filter_ionize_2h` (write)
- `GET /api/temperature` - Get current temperatures from ESP32 (auth)
- `POST /api/esp32/temperature` - Receive temperature data from ESP32 (API key auth)
- `GET /api/esp32/sensors` - List ESP32 sensors with config (auth)
- `PUT /api/esp32/sensors/{address}` - Update sensor role/calibration (write)
- `GET /api/settings/heat-target` - Get heat-to-target settings (auth)
- `PUT /api/settings/heat-target` - Update heat-to-target settings (admin only)
- `POST /api/schedule` - Schedule a future action (write)
- `GET /api/schedule` - List scheduled jobs (auth)
- `DELETE /api/schedule/{id}` - Cancel scheduled job (write)
- `POST /api/schedule/{id}/pause` / `DELETE .../pause` - Pause a recurring job until resumed / resume it (write). Persistent `storage/state/pause-{id}.json`; `cron-runner.sh` honours it on every fire and never consumes it (a skip file is consumed after one run). Pausing a ready-by job returns 409 `ready_by_in_flight` between its wake-up (read from its crontab entry) and its ready-by time, because the wake-up has already started or scheduled today's heat as a separate one-off that neither pausing nor deleting the daily job reaches
- `POST /api/schedule/{id}/run-once` / `DELETE .../run-once` - While paused, let the next scheduled run go ahead, then stay paused / withdraw that (write). The inverse of skip: a dated token `storage/state/run-once-{id}.json` whose `run_date` is the **server-local date of the cron's next actual fire, read from the crontab** (for a ready-by job that's the wake-up, not the ready-by; prod's server is Eastern while jobs are Pacific). `cron-runner.sh` reads it only inside its pause check: date = today → consume and run; date past or unreadable → consume and stay paused; date future → leave it (cron on the host starts up to ~40 s late). Resume, re-pause and delete remove the token; rescheduling re-dates it. The list reports `runOnce` and `runOnceAt` (the time the user sees: ready-by for ready-by jobs). 500 if the job has no crontab entry to date the run by
- `GET /api/users` - List users (admin only)
- `POST /api/users` - Create user, optionally `role: readonly` (admin only)
- `DELETE /api/users/{username}` - Delete user; also revokes that user's tokens (admin only)
- `POST /api/maintenance/logs/rotate` - Rotate log files (write; called by cron as `cron-system`)

## DRY Principles

### General Guidance

When implementing features that involve system-level operations (cron, timezones, external APIs), always check if a centralized service already exists. Duplicating this logic leads to subtle bugs.

**Before writing new code, check for existing services:**
- Timezone conversion → `TimeConverter`
- Cron scheduling → `CronSchedulingService`
- External API calls → Use existing client interfaces (`IftttClientInterface` — the
  hardware-actuation seam, implemented by `IotApiClient`; `HealthchecksClientInterface`)
- Crontab operations → `CrontabAdapterInterface`

### Cron Scheduling (CRITICAL)

**NEVER schedule cron jobs by directly formatting cron expressions.** Always use `CronSchedulingService`.

**Why this matters:** Cron daemon runs in the OS system timezone (e.g., `America/Los_Angeles`), but PHP often runs in UTC. Using `date_default_timezone_get()` or `date()` to format cron expressions causes jobs to fire hours early or late.

**Correct approach:**
```php
// One-time job at specific timestamp
$this->cronSchedulingService->scheduleAt($unixTimestamp, $command, $comment);

// Recurring daily job with timezone offset (e.g., "06:30-08:00" for 6:30 AM Pacific)
$this->cronSchedulingService->scheduleDaily($timeWithOffset, $command, $comment);

// Get cron expression without scheduling (for healthchecks, logging)
$cronExpr = $this->cronSchedulingService->getCronExpression($timestamp, useUtc: true);
```

**Wrong approach (DO NOT DO THIS):**
```php
// WRONG: Uses PHP timezone, not system timezone where cron runs
$dateTime = new DateTime('@' . $timestamp);
$dateTime->setTimezone(new DateTimeZone(date_default_timezone_get())); // BUG!
$cronExpr = sprintf('%d %d %d %d *', $minute, $hour, $day, $month);
$this->crontabAdapter->addEntry("$cronExpr $command");
```

**When is direct CrontabAdapter use acceptable?**
- Reading entries (`listEntries()`) - no timezone conversion needed
- Deleting entries (`removeByPattern()`) - pattern matching only
- Static schedules (e.g., `MaintenanceCronService` uses hardcoded `0 3 1 * *`)

**When MUST you use CronSchedulingService?**
- Any dynamic scheduling based on user input or timestamps
- Any job where the fire time matters (heat-target, scheduled equipment control)

## Git Workflow

**The path to production is three pushes — no pull request.**

```bash
git commit ...                  # 1. commit locally, on main
git push origin main            # 2. publish to main on origin
git push origin main:production # 3. fast-forward production on origin -> deploys
```

Step 3 moves `origin/production` and triggers the auto-deploy to the live server.

**PRs to production were retired 2026-08-11.** They were a review gate with no reviewer —
cargo cult. Validation is the full local suite (`./scripts/test.sh`: backend, frontend
unit, esp32, e2e). Green suite is the gate; there is nothing else to wait for.

**IMPORTANT: Never push to `production` without an explicit user ask.** Removing the PR
removed the ceremony, not the decision. Finishing an implementation, a green suite, or a
plan whose last step says "deploy" do NOT authorize step 3 on their own — `production`
ships to real hardware immediately. Do steps 1 and 2, report that it is ready, and wait to
be asked. Once asked, run step 3 yourself; don't ask again.

**IMPORTANT: Never work directly on the `production` branch.**

- Local development is always on `main`. Commits are authored on `main`, never on
  `production` — step 3 only fast-forwards the branch pointer.
- If you find yourself on `production`, switch to `main` before making changes.
- The `production` branch represents what's deployed to the live server.

**IMPORTANT: Code flows one direction only: main → production. Never merge production back into main.**

- Do NOT run `git merge origin/production` or similar commands
- To sync local main, use `git pull origin main` (not production)
- Because deploys are now fast-forwards, `production` should stay an ancestor of `main`
  with no divergent history. If `git push origin main:production` is ever rejected as
  non-fast-forward, something was committed directly to `production` — stop and ask
  rather than forcing it.

## Production Server Access

**CRITICAL: FTP access is READ-ONLY for debugging. NEVER upload files via FTP.**

**To fetch production logs, use `backend/scripts/fetch-prod-logs.py`** — there is no log
HTTP API. `python3 backend/scripts/fetch-prod-logs.py --since "2 days ago" -o <dir>` mirrors
every log and state file listed below (plain python3, no packages). **Read
[`docs/production-logs.md`](docs/production-logs.md) before analysing them** — it documents
each file's fields, the time zone each log uses (cron.log is server-local Eastern; the JSON
logs are UTC), and the raw-vs-calibrated temperature convention (offsets are °C: the water
probe's 0.4 is +0.72°F).

FTP credentials in `backend/config/env.network.conveniences` provide access to the production server for **diagnostic purposes only**:
- Reading log files:
  - `storage/logs/api.log` — HTTP request log (one JSON line per request)
  - `storage/logs/cron.log` — scheduled job execution
  - `storage/logs/equipment-events.log` — heater/pump state transitions, stall detection
  - **`logs/events.log`** — device-call outcomes (`iot_api_live` entries with the HTTP
    code returned by iot-api). Note this is `backend/logs/`, **not**
    `backend/storage/logs/` — it is wired separately in `public/index.php`
    (`$logFile = __DIR__ . '/../logs/events.log'`). This is the log that answers "did we
    actually try to actuate, and what came back?"
- Checking state files (`storage/state/*.json`)
- Investigating production issues

**Deployment rules:**
- ALL code changes MUST go through the git workflow: commit → `push origin main` → `push origin main:production`
- NEVER use FTP, curl, or any other method to upload/modify files on production
- Even for urgent hotfixes, use the git workflow (it only takes a minute)

**LiteSpeed/ModSecurity quirk:** The shared hosting blocks empty POST requests with 403 Forbidden. Any curl POST must include a body (use `-d '{}'` for endpoints that don't require parameters).

## Development Methodology: TDD Red/Green

**All new functionality MUST follow Test-Driven Development:**

1. **RED**: Write a failing test first, run to prove it fails
2. **GREEN**: Write minimal code to pass, run to prove it passes
3. **REFACTOR**: Clean up while keeping tests green
4. **REPEAT**: Build functionality incrementally with test coverage

### Key Principles
- Never skip the RED step - running before implementation proves the test can fail
- Small increments - each test covers one small behavior
- Console debugging is temporary - remove `console.log`/`var_dump` after fixing

## Critical Safety - Hardware Control

**This system controls real hardware!** In `live` mode these endpoints reach the physical heater, pump and ionizer through iot-api → Home Assistant → Tuya (see "Hardware Control Path" above).

### Environment Configuration

The app uses **file-based configuration** via `backend/.env`:

```
backend/
├── .env                          # Active config (gitignored, created by test script or manually)
├── config/
│   ├── env.development           # Local dev (stub mode)
│   ├── env.testing               # For tests (stub mode, has JWT_SECRET)
│   ├── env.staging               # Staging server (live mode)
│   ├── env.production.example    # Production template (live mode)
│   ├── env.production            # gitignored — mirror of the DEPLOYED .env
│   └── env.network.conveniences  # gitignored — LOCAL-ONLY operator credentials
```

**Two gitignored local files, and the split between them is load-bearing** (2026-08-11):

- `config/env.production` holds **exactly** the key set present in the deployed
  `backend/.env` — nothing more. It is a readable mirror/backup, not the deploy source:
  `.github/workflows/deploy.yml` builds the server's `.env` from GitHub Actions secrets
  and excludes `**/config/env.*` from the FTP upload.
- `config/env.network.conveniences` holds credentials that must **never** reach the
  cPanel server: `FTP_*`, `MIKROTIK_*`, `UNIFI_*`, `UBNT_*`, `ESP32_WIFI_*`. No backend
  code reads any of them; only `scripts/fetch-prod-logs.py` (FTP, read-only) does.

These used to be one file. That made the obvious operator move — "copy `env.production`
up to the server as `.env`" — silently over-share 13 unrelated secrets, including router
and access-point admin passwords. **Do not park convenience credentials back in
`env.production`.** If you add a key there, it should be because the deployed app reads it.

**For testing:** The `./scripts/test.sh` script automatically configures `.env` correctly.

**For development:**
```bash
cp backend/config/env.development backend/.env
```

**For production:**
```bash
cp backend/config/env.production.example backend/.env
# Edit .env to add the real secrets: IOT_API_JWT (hardware actuation via iot-api),
# JWT_SECRET, ESP32_API_KEY, HEALTHCHECKS_IO_KEY. IFTTT_WEBHOOK_KEY is only needed
# if you roll back to IftttClientFactory in public/index.php.
```

### External API Mode Configuration
A unified `EXTERNAL_API_MODE` controls ALL external service calls (iot-api, Healthchecks.io):

```bash
# In .env file:
EXTERNAL_API_MODE=stub   # Development/Testing: simulated calls (safe)
EXTERNAL_API_MODE=live   # Production: real API calls (requires keys)
```

**Mode behavior:**
- `stub` - All external APIs use simulated responses (no network calls)
- `live` - All external APIs make real calls (requires API keys)

**Safety rules:**
- Always use `EXTERNAL_API_MODE=stub` during development and testing
- Never commit `backend/.env` (it's gitignored)
- The test script automatically sets stub mode
