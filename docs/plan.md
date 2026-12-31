# webroster-adms-server: Multi-Agent Development Plan

ANov 13, 2026 · @Xavier

## Summary

webroster-adms-server works and is under active development, but it runs on an end-of-life framework and has open security gaps around biometric data. Fix those first, then refactor, redesign and document with a six-role Ruflo swarm.

The server speaks ZKTeco's ADMS PUSH protocol to biometric time clocks. It stores attendance punches plus fingerprint and face templates, and syncs employees and punches with WebRoster per office (oficina) and company (empresa). The last merge (PR #98, face-pull follow-ups) landed today.

Three things set the order of this plan:

1. **Security hotfixes come first.** Account sign-up is reachable without logging in. The device endpoints accept any serial number. Biometric payloads are written to log files. These are quick fixes with outsized risk.
2. **The platform upgrade has a hard deadline.** The app is on Laravel 10, whose security fixes ended February 4, 2025, and on PHP 8.2, which loses security support on December 31, 2026. Target PHP 8.4 + Laravel 13.
3. **Refactor, frontend and docs follow.** Once the code is safe and supported, the swarm splits the two 700-line controllers, raises test coverage, rebuilds the admin UI and writes the docs.

Each workstream below lists its owner agent, deliverables and the gate it must pass. The repo setup section has the files and commands to start the swarm.

## Current state

The core protocol and biometric logic is solid and partly tested. Everything around it (platform, auth, UI, ops, docs) still looks like the open-source fork it started from (saifulcoder/adms-server-ZKTeco). Audited at commit `b08144e`; `main` re-audited at `df64b3b` on Dec 31, 2026 (below).

| Area | What's there today |
| --- | --- |
| Stack | PHP 8.2, Laravel 10, Sanctum 3, MySQL 8 (SQLite in tests), Blade views |
| Device protocol | `/iclock/*` routes in `iclockController` (719 lines): handshake, record push, command polling, command acks, biometric queries, log upload |
| Admin UI | 23 Blade views; `DeviceController` (716 lines) handles devices, offices, attendance, fingerprints and the monitor screen |
| Domain | 14 models (Device, Attendance, Agente, Oficina, Fingerprint/Face templates, Command...), 12 services, 37 migrations |
| WebRoster integration | Outbound: punches and employee sync per office, using a per-office token. Inbound: `/api/empresa/devices`, authenticated with hashed per-empresa API keys (well built) |
| Scheduled jobs | Attendance sync and device-status check every minute; offset monitor every 5 minutes; station employee sync daily at 08:00 |
| Tests | 10 test files, about 72 tests, concentrated on fingerprint pull (35) and the biometric parser (14) |
| CI | GitHub Actions: PHPUnit on PHP 8.2 / SQLite. No linting, static analysis or dependency audit |
| Frontend | Bootstrap 5.0, jQuery 3.5.1, DataTables 1.11 and Font Awesome 5, all from public CDNs. Vite is configured but unused by the layout. English, Spanish and Indonesian strings |
| Deploy | Dockerfile + docker-compose (PHP-FPM, Nginx, MySQL, phpMyAdmin) |
| Docs | README is still the upstream fork's, plus a WebRoster API section. No architecture, protocol or ops docs. No CLAUDE.md |

**Gaps that drive this plan:**

- Laravel 10 is past end of life and PHP 8.2 is weeks from it.
- Several security issues on the paths that touch biometric data (Security workstream lists them).
- Two 700-line controllers mix protocol handling, UI and business rules, so changes are risky.
- No user roles: every account can wipe fingerprints from devices.
- `device_logs` and log files store full request payloads with no retention policy.
- The admin UI depends on outdated CDN assets and has no shared components.

**Audit of `main` at `df64b3b` (Dec 31, 2026).** PRs #110–#118 (empresa agents API, device admins, zero-padded PIN dedupe, received-employees page, devices and monitor pages) merged straight to `main` without the review pipeline and are probably in production. They added three migrations, including a BIGINT widening of `attendances.employee_id`. They made S3, S5 and S7 worse, and the audits found new findings N1–N9 (Security workstream) and stability items R1–R12 (Coding workstream). `/iclock` handshake and response bodies did not change, but device command contents did (unpadded PINs, `Pri` from `is_device_admin`, command order), without byte-exact contract tests or a canary.

## Target architecture

&#91;embedded content: target architecture · 3 entry points, 4 layers\]

Clocks, admins and WebRoster each get their own entry point with its own authentication. Heavy ingest and WebRoster sync move to a queue, so a clock's request returns quickly. The highlighted device gateway is the biggest change from today.

## Agent team and orchestration

&#91;embedded content: agent team · coordinator, 6 specialists, gates\]

You set each phase's goal; the Ruflo coordinator breaks it into tasks for the specialist agents. Every pull request must pass the quality gates, and nothing reaches `staging` or `main` without your merge. Use a hierarchical topology: Ruflo recommends it for coding work because the coordinator keeps agents from drifting off task.

## Architecture workstream

**Owner:** architect agent. **Output:** one ADR (architecture decision record) per decision in `docs/adr/`, approved by you before coding agents start on it.

| ADR | Decision to make | Proposed direction |
| --- | --- | --- |
| 001 | Upgrade path | PHP 8.2 → 8.4 and Laravel 10 → 11 → 12 → 13, one major per PR. Keep the current folder layout during the upgrade; adopting Laravel 11's slimmer structure is optional and later. |
| 002 | Device protocol isolation | Move `/iclock/*` out of `routes/web.php` into `routes/device.php` with a minimal middleware group: no session, cookies or CSRF. Add a device-auth middleware that admits only registered, enabled serial numbers, plus rate limiting. |
| 003 | Split the large controllers | `iclockController` → handshake, record-ingest, command-queue and query-data handlers. `DeviceController` → devices, offices, attendance, biometrics and monitor controllers. Protocol responses must stay byte-identical. Scope includes the `devicecmd` delete-ack hook on `device_employees` and the dedupe command types (`dedupe_delete`, `dedupe_fingertmp`). |
| 004 | Background work | Move biometric ingest and WebRoster pushes onto a real queue (Redis or the database driver; today `QUEUE_CONNECTION=sync`) so clocks get fast responses. Scope includes command queueing from `Device::uploadUsers()` and `makeAdmin()`, overlap guards on scheduled commands and explicit timeouts on every WebRoster HTTP call. |
| 005 | Data retention | `device_logs`, `log_entries` and `finger_log` become prunable models with a retention window. Logs keep metadata only, never payloads. Also `device_employees`, which holds employee names per terminal. |
| 006 | Authorization | Roles (admin, operator, viewer) via Laravel policies, optionally scoped per empresa. Audit logs record the acting user's id, not their email (today `AgentesController::setAdmin`). |
| 007 | Biometric data at rest | Encrypt fingerprint and face templates and the per-office WebRoster tokens with Laravel encrypted casts. Measure the ingest cost first. |

The architect also reviews every PR that crosses a module boundary and keeps `docs/architecture.md` current.

## Security workstream

**Owner:** security-auditor agent. It verifies each finding below, writes a failing regression test, then hands the fix to a coder. Severity is my assessment from reading the code; the agent should confirm each one.

| ID | Severity | Finding | Where | Fix |
| --- | --- | --- | --- | --- |
| S1 | Critical | Anyone can create an account: `POST /registration-user` has no auth middleware, and every account is effectively an admin | `routes/web.php`, `AuthController` | Remove public sign-up; create users with an artisan command or an admin-only screen |
| S2 | High | Device endpoints accept any serial number and auto-create devices (`updateOrInsert`), so a spoofed clock can inject punches and biometric data | `iclockController` | Admit only registered, enabled serials; optional IP allowlist per office; rate limit |
| S3 | High | Full request bodies (biometric templates) and headers are written to log files and `device_logs` | `RequestLogger`, `Log::info($request->all())` calls, `device_logs.data` | Log metadata only; purge existing logs; retention policy |
| S4 | High | Laravel 10 and PHP 8.2 are end of life or nearly so, so new advisories won't be patched | `composer.json`, `Dockerfile` | Platform upgrade (ADR 001) |
| S5 | Medium | State-changing actions use GET (delete device or office, restart, populate), so a link or image tag can trigger them | `routes/web.php` | POST/DELETE with CSRF and a confirmation step |
| S6 | Medium | Stored XSS: the employee name is printed unescaped with `{!! !!}` | `devices/attendance.blade.php` | Use `{{ }}` and audit other raw output |
| S7 | Medium | No authorization: any user can wipe fingerprints or restart clocks | All admin routes | Roles and policies (ADR 006) |
| S8 | Medium | Unauthenticated extras: `/api/test` exposes the latest error, `/iclock/test` exists, and `/iclock/upload-log` takes any file with an unchecked `sn` | `routes/web.php`, `iclockController` | Remove, or require device auth plus size limits |
| S9 | Medium | Login has no rate limiting, and passwords are capped at 12 characters | `AuthController` | Throttle; allow long passwords; optional 2FA |
| S10 | Medium | docker-compose publishes MySQL and phpMyAdmin with default credentials; the image installs dev dependencies | `docker-compose.yml`, `Dockerfile` | Separate production compose; no public DB or phpMyAdmin; `composer install --no-dev` |
| S11 | Low | WebRoster per-office tokens stored in plain text | `oficinas.token` | Encrypted cast (ADR 007) |
| S12 | Low | `/api/agentes/bulk-upsert` is unauthenticated and points to a method that doesn't exist | `routes/api.php` | Remove, or implement behind `empresa.key` |
| S13 | Low | Outdated CDN scripts (jQuery 3.5.1) loaded without integrity hashes | `layouts/app.blade.php` | Bundle with Vite (Frontend workstream) |

**Findings from the audit of `main` at `df64b3b`.** These are open in production. Details stay out of this public file; the security-auditor holds them. Severities confirmed by the security-auditor (Dec 31, 2026).

| ID | Severity | Finding | Where | Fix | Depends on |
| --- | --- | --- | --- | --- | --- |
| N1 | High | Employee names go into device command strings without sanitising protocol separators, so a crafted name can change the command a terminal runs | `PopulateEmployeesService.php:103` (and every builder of `DATA UPDATE USERINFO`) | Strip or reject control and separator characters in one shared command builder; contract test for the exact bytes | T1 |
| N2 | Medium | Empresa API keys have no scopes: any valid key of an empresa can use the new write endpoint that grants terminal admin rights on that empresa's terminals (impact stays inside the empresa; tenant scoping is tested) | `routes/api.php` (`POST /api/empresa/agentes/{idagente}/admin`), `empresa.key` middleware | Scoped keys (read vs. write), deny write by default, audit log per call | Open question on keeping setAdmin live |
| N3 | Medium | `devicecmd` accepts acknowledgements from serial numbers the server doesn't know, and matches them against any device's commands, so recorded command state can be changed | `iclockController.php:204` | Ignore acks without a registered, enabled device, and always match acks to the sending device's commands (scope by `device_id`) | S2 enforcement (S2-E) |
| N4 | Medium | The handshake returns exception text to the caller on errors | `iclockController.php:111` | Generic error response; log only the exception class. Device contract change: contract test first | T1 |
| N5 | Low | `is_device_admin` is in `$fillable`; no current path mass-assigns it, but a future fill from external data could grant terminal admin | `app/Models/Agente.php` `$fillable` | Remove from `$fillable`; set only through `MakeAgentAdminService` | — |
| N6 | Low | Database exceptions are logged with their bound values, which can include employee names and PINs | `FingerprintIngestService.php:169` | Log the exception class and SQLSTATE only | S3 (#106) |
| N7 | Medium | `yajra/laravel-datatables` has critical/high advisories, but is unused and not reachable (imported at `DeviceController.php:8`, never called) | `composer.json` | Remove the package | — |
| N8 | High | `composer audit` reports 89 advisories; most are fixed only by the platform upgrade | `composer.lock` | S4 (ADR 001); take patch-level fixes that don't need a major upgrade now; `composer audit` gate in CI | S4 |
| N9 | Medium | `/iclock/upload-log` (and `/iclock/querydata` until #108 merges) sit behind CSRF, so terminals likely get 419 | `routes/web.php`, CSRF middleware | Exempt or remove per the S8 decision; long term, `routes/device.php` (ADR 002) | #108, S8 (#105) |

**Worse on `main`:** S3 (new payload-adjacent logs, see N6; employee records written for any serial in `device_employees`), S5 (`GET devices/{id}/populate` now queues the whole roster plus every stored fingerprint) and S7 (new admin actions: device admin from the web and the API, the dedupe command, with no roles).

**Add to CI:** `composer audit`, `npm audit`, secret scanning (for example gitleaks) and Larastan.

**Gate:** no Critical or High finding open before the upgrade branch merges. Any PR that touches routes, auth, `/iclock` or biometric data needs the security agent's sign-off.

## Coding workstream

**Owners:** two backend-coder agents, each working in its own git worktree on one task per branch. PRs target `staging`; you promote `staging` to `main`, the flow CI already runs on.

**Standards** (written into CLAUDE.md so every agent follows them):

- Formatting with Laravel Pint (already a dev dependency), enforced in CI.
- Static analysis with Larastan, starting at level 5 and raising it as the code is cleaned up.
- Validation in Form Request classes; thin controllers that call services.
- `declare(strict_types=1)` and typed properties in new or touched files.
- Never log request bodies, templates, tokens or keys. Log serial number, endpoint, record counts and outcome.
- Device responses (`/iclock/*`) are a contract: any change needs a contract test showing the exact bytes before and after.
- No new CDN dependencies; frontend assets go through Vite.

**Backlog, in order:**

| # | Item | Phase | Depends on |
| --- | --- | --- | --- |
| 1 | Security fixes S1, S2, S3, S5, S6, S8, S9, S12 | 1 | Security tests written first |
| 2 | Production-safe Dockerfile and compose (S10) | 1 | — |
| 3 | PHP 8.4 compatibility pass (deprecations, dependency bumps) | 2 | Characterization tests |
| 4 | Laravel 11, then 12, then 13; Sanctum bump (yajra DataTables is removed by N7, not bumped) | 2 | Item 3 |
| 5 | `routes/device.php` + device-auth middleware (ADR 002) | 3 | Item 4 |
| 6 | Split `iclockController` into handlers (ADR 003) | 3 | Contract tests |
| 7 | Split `DeviceController`; `fill or delete the empty OficinasController and PushChecadasController stubs` | 3 | Item 4 |
| 8 | Queue worker for ingest and WebRoster sync (ADR 004) | 3 | Item 6 |
| 9 | Roles and policies (ADR 006, S7) | 3 | Item 7 |
| 10 | Prunable logs and encrypted columns (ADR 005, 007, S11) | 3 | Item 8 |

**Audit follow-ups (`main` at `df64b3b`), in order of risk to clocks in the field.** Each item is one branch from `staging`, after the sync (Roadmap). Changes on the `/iclock` path need a contract test first and a canary by serial number.

Security fixes (findings in the Security workstream):

- [ ] **S2-E** (High, Phase 1 after the log-only week, `iclockController`, device-auth middleware): switch S2 from log-only to enforce, including the `devicecmd` ack path (N3). Depends on #107 merged in log-only mode (your decision), a week of log-only data and your confirmed serial list.
- [ ] **N1** (High): one sanitising builder for device command strings. Depends on T1.
- [ ] **N2** (Medium): scoped empresa keys; write scope required for setAdmin. Depends on the open question on keeping setAdmin live.
- [ ] **N7** (Medium): remove `yajra/laravel-datatables`. Phase 1, alone on `composer.json`.
- [ ] **N8** (High, closes with item 4 in Phase 2): patch-level `composer audit` fixes now; the rest with item 4. One PR at a time on `composer.json`.
- [ ] **N5** (Low): `is_device_admin` out of `$fillable`.
- [ ] **N4** (Medium): generic handshake error. Depends on T1.
- [ ] **N9** (Medium): CSRF on `/iclock/upload-log`. Depends on #108 and the S8 decision (#105).
- [ ] **N3** (Medium): drop acks from unknown serials and scope ack matching by `device_id`. Depends on S2-E.
- [ ] **N6** (Low): log exception class and SQLSTATE only. Depends on #106.

Stability fixes (R = reliability):

- [ ] **R1** (High, migration `2026_12_22_000001`): the INT→BIGINT change on `attendances` copies the table and blocks punch inserts while it runs. If it hasn't run in production: run it by the runbook (D3) in a quiet window, with a low `lock_wait_timeout` or an online schema-change tool. Depends on the open question on whether it already ran.
- [ ] **R2** (High, same migration `down()`): narrowing back to INT fails or truncates once larger IDs exist. Make `down()` a guarded no-op. Before the next `staging`→`main` promotion.
- [ ] **R3** (High, Phase 1, `iclockController::receiveAttendanceRecords`): one bad punch line makes the whole batch fail, the clock resends it forever, and earlier lines are inserted again each time (no unique key). Per-line error handling plus a dedupe key on punches; then check production for duplicates from stuck periods. Depends on T1; the key is a large-table migration (D3 runbook).
- [ ] **R4** (High, Phase 1, `app/Console/Kernel.php`, `SyncronizeAttendance`): the punch sync to WebRoster can overlap, has no limit and no HTTP timeout, so punches can be sent twice. `withoutOverlapping()`, chunking, `Http::timeout()` on every WebRoster call. Feeds ADR 004.
- [ ] **R5** (High, Phase 1, `DedupePaddedPinsService`): no check that the padded user and the plain user are the same person before fingerprints are copied. Require a name match or proof that this server created the padded user.
- [ ] **R6** (High, Phase 1, `DedupePaddedPinsService`): nothing confirms the plain user survives the delete of the padded one on every firmware. Query the terminal's users after the delete; no `--apply` beyond one serial until the canary passes (open question).
- [ ] **R7** (Medium, `Device::pendingCommands()`, `GET devices/{id}/populate`): the populate GET now queues the whole roster and all fingerprints, and each poll loads every pending command. Limit in SQL; the POST comes with #104 (S5).
- [ ] **R8** (Medium, `config/adms.php` `admin_privilege`): one global `Pri` value for every firmware, and a full upload resets admins set at the terminal. Per-device (or per-firmware) privilege; canary one serial.
- [ ] **R9** (Medium, `iclockController::deviceCommand`): the delete-ack hook shares the loop's try, so one failure drops the remaining acks. Own try. Depends on T1.
- [ ] **R10** (Medium, `DeviceController::monitor`, `receivedEmployees`, `Device::getTimezoneDiscrepancyCount`): one query per device and unindexed scans on `attendances` every 30 s per open board. Index `(sn, created_at)` (R1 runbook), cache the board, limit `receivedEmployees`.
- [ ] **R11** (Medium, `DeviceController::fixAttendance`): now sends the terminal's time instead of the server's, and calls WebRoster in the web request with no timeout. Depends on the open question on what "fix" should send.
- [ ] **R12** (Low, `DedupePaddedPinsService`): concurrent runs never settle. Lock per device.

## Testing workstream

**Owner:** test-engineer agent. Its first job is a safety net: tests that pin down today's behavior before the upgrade and refactor touch anything.

1. **Device contract tests.** Capture real request bodies from your clocks (with templates replaced by fake data), save them as fixtures per firmware/push version, and assert exact responses for handshake, `cdata` (ATTLOG, OPLOG, biometric data), `getrequest`, `devicecmd` and `querydata`.
2. **Characterization tests** for every admin route in `DeviceController` and `AgentesController`, before they are split.
3. **Access tests** for every route: guest is redirected, viewer gets 403 where needed, admin succeeds. They become the proof that S1, S5 and S7 are fixed.
4. **Security regression tests:** one per finding, written failing first.
5. **WebRoster integration** faked with `Http::fake`, covering timeouts, 401s and partial failures.

**Audit follow-ups (`main` at `df64b3b`):**

- [ ] **T1** Byte-exact contract tests for the command strings `main` changed: `DATA UPDATE USERINFO` (unpadded PIN, `Pri` for admin and normal users), `DATA UPDATE FINGERTMP`, `DATA DELETE USERINFO`, and the order of commands in a `getrequest` response. Today's tests use regex or `contains`. Blocks N1, N4, R3 and R9.
- [ ] **T2** Access tests for `GET received-employees` and `POST agentes/{agente}/admin`, added on #104 (S5).
- [ ] **T3** Failing regression tests for N1–N6 and N9, one per finding, before each fix.
- [ ] **T4** Tests for R2–R12, starting with failure paths: a bad punch line in a batch, overlapping sync runs, a WebRoster timeout, a dedupe of two different people, a missing `device_employees` table during acks.
- [ ] **T5** Re-run the full suite after each PR refresh in Phase 1a, including #104 after its hand-resolved conflict. Earlier trial-merge runs do not count once a PR is refreshed.

**CI changes:**

- Add a MySQL 8 job next to SQLite. The activity chart uses MySQL's `DATE_FORMAT`, so that path can't run on SQLite.
- Run on PHP 8.2 and 8.4 while the upgrade is in progress, then 8.4 only.
- Turn on coverage (pcov) and fail a PR that lowers it.

**Proposed targets:** 80% line coverage on `app/Services` and the protocol handlers, 60% overall by the end of Phase 3.

**Before each release:** run it for a week on staging with at least one real clock of each model before promoting to `main`.

## Frontend design workstream

**Owner:** frontend-designer agent. Goal: an admin UI that shows the health of the clock fleet at a glance, built from shared components and bundled locally.

**What's there:** 23 Blade views on one layout. That layout loads Bootstrap CSS 5.0.1 but Bootstrap JS 5.0.2, plus jQuery 3.5.1, DataTables 1.11.4 and Font Awesome 5, all from public CDNs. The monitor page alone is 355 lines. Strings exist in English, Spanish and Indonesian.

**Plan:**

1. **UI audit:** screenshots of every screen with problems marked (layout, empty states, error states, mobile, contrast).
2. **Design tokens** in `resources/sass/_variables.scss`: colors, spacing, type, and status colors for online / offline / alert / pending.
3. **Vite bundle:** Bootstrap 5.3 (adds light and dark mode), DataTables 2, icons. Remove every CDN tag, which also fixes S13.
4. **Blade components:** layout, page header, card, status badge, data table, flash message, and a confirm-delete form that sends POST/DELETE (supports S5).
5. **Mockups first, then build**, in this order: device monitor (online/offline per office, last punch, pending commands), device detail, attendance with filters and the fix flow, employee sync, fingerprints and faces, offices, login. Add a user-management screen to replace public sign-up.
6. **Accessibility:** WCAG 2.2 AA contrast, keyboard navigation, form labels; usable on a tablet.

**Gate:** you approve the mockups before implementation; Lighthouse accessibility score of 90 or higher on each rebuilt screen.

## Documentation workstream

**Owner:** docs-writer agent. It drafts the set below, then checks every PR: code that changes behavior without a docs change goes back to its author. The comments in `config/adms.php` are already excellent protocol notes; harvest them.

| File | Contents | When |
| --- | --- | --- |
| `README.md` | Rewrite: what it is, quickstart with Docker, configuration, links to the rest | Phase 0 |
| `CLAUDE.md` | Project rules for agents (see Repo setup) | Phase 0 |
| `docs/security.md` | Threat model, how biometric data is handled, vulnerability reporting | Phase 1 |
| `docs/adr/*.md` | One file per architecture decision | Phases 1–3 |
| `docs/adms-protocol.md` | Endpoints, TransFlag, push versions, command queue, firmware quirks, biometric types | Phase 2 |
| `docs/webroster-integration.md` | Outbound sync with per-office tokens; inbound empresa API and key management | Phase 2 |
| `docs/api/openapi.yaml` | OpenAPI spec for `/api/empresa/*`; replaces the Postman collections | Phase 2 |
| `docs/architecture.md` | Components, data flow, the diagram from this plan | Phase 3 |
| `docs/operations.md` | Deploy, scheduler and queue worker, backups, log retention, monitoring, onboarding a new clock | Phase 3 |
| `docs/design-system.md` | Tokens, components, screen patterns | Phase 4 |
| `CHANGELOG.md`, `CONTRIBUTING.md` | Release notes per merge to `main`; branch and PR rules | Phase 0, then ongoing |

**Audit follow-ups (`main` at `df64b3b`):**

- [ ] **D1** `docs/webroster-integration.md` and `docs/api/openapi.yaml`: `GET /api/empresa/agentes`, `GET /api/empresa/agentes/{idagente}` and `POST /api/empresa/agentes/{idagente}/admin`, with the key scopes from N2.
- [ ] **D2** `docs/adms-protocol.md`: `ADMS_ADMIN_PRIVILEGE` and firmware differences, the admin `USERINFO` record, the `devicecmd` delete-ack hook, and the zero-padded PIN quirk (terminals compare PINs as text).
- [ ] **D3** `docs/operations.md`: `employees:dedupe-pins` runbook (report first, one serial, check the terminal, then widen; until it runs, a removed employee's leftover zero-padded user stays on the terminal); migration deploy order (migrations before code); the large-table migration runbook for R1, R3 and R10 (row count, quiet window, lock timeout or online schema change, rollback by redeploying older code); monitoring of stuck clocks and the command queue.
- [ ] **D4** `docs/operations.md` monitoring screens: the devices page grouped by office, the monitor board, the received-employees page (`GET /received-employees`), and `monitor:desfases --threshold=5` (offsets from `Attendance::desfaseMinutes()`, office shown by `ubicacion`).
- [ ] **D5** `CHANGELOG.md` (once it exists): entries for #110–#118, the `device_employees` table, `attendances.employee_id` as BIGINT, and `ADMS_ADMIN_PRIVILEGE`.
- [ ] **D6** `README.md` cleanup (pre-existing): replace the upstream clone URL, the Postman link and the author and donation blocks with this project's quickstart; fix "PHP >= 8.0" and the "Monitoring Device Status" text.
- [ ] **D7** `README.md` empresa key section: say that keys are unscoped today (N2). In progress as PR #120 (`docs/readme-empresa-key-scope`), stacked on #119.
- [ ] **D8** `docs/security.md` (security-auditor, on #109): record that one unscoped empresa key can grant device admin rights, tied to N2.

## Roadmap

&#91;embedded content: roadmap · 6 phases, Nov 2026 to Feb 2027\]

Phase 1a below is a sub-step of Phase 1, not a seventh phase. The dates are a proposal; adjust them to your availability for reviews. Each phase ends at a gate you sign off:

| Phase | Gate to pass |
| --- | --- |
| 0. Setup + baseline | CLAUDE.md, agents and plan committed; Pint, Larastan and `composer audit` running in CI; baseline tests green |
| 1a. Sync `main` into `staging` | #119 merged; open PRs refreshed in the order below; no direct merges to `main` while Phase 1 is open |
| 1. Security hotfixes | S1–S3, S5, S6, S8, S9, S12 fixed with regression tests; security agent re-audit finds no Critical or High, except N8 (closes with item 4 in Phase 2) and S2-E (after its log-only week). Pending human confirmation: N1, N2 and N7 fixed or decided; T1 and R1–R6 done |
| 2. PHP 8.4 + Laravel 13 | Full suite green on PHP 8.4 and MySQL; one week on staging with real clocks; deployed by a new target date (open question: PHP 8.2 security support ends Dec 31, 2026) |
| 3. Refactor + tests | ADRs 002–007 implemented; contract tests unchanged; coverage targets met |
| 4. Frontend redesign | Mockups approved; no CDN assets; accessibility score 90+ |
| 5. Docs | Every file in the docs set exists and matches the code |

**Phase 1a steps (sync `main` into `staging`):**

- [ ] Merge #119 (`chore/sync-main-into-staging`, a `--no-ff` merge of `main` into `staging`; files identical to `main` at `df64b3b`, nothing staging-only lost), then #120 (D7) right after it.
- [ ] Refresh the open PRs from `staging` one at a time, re-running the suite after each, because #100, #101, #104, #105 and #107 all touch `routes/web.php`: #99 → #100 (S1) → #101 (S9) → #102 (S12) → #103 (S6) → #104 (S5) → #105 (S8) → #106 (S3) → #107 (S2) → #108 (CSRF) → #109 (docs).
- [ ] #104: resolve the conflict in `resources/views/devices/index.blade.php` by hand (POST forms on `main`'s new layout), add T2, get a fresh security review. Land it early: populate is now a heavy action.
- [ ] #106 and #107: re-review against the new code paths (`device_employees` writes for any serial number, N6). #107 must also cover the `devicecmd` ack path (N3): in log-only mode it logs acks from unknown or disabled serials; S2-E then enforces.
- [ ] Promote `staging` to `main` only through the normal gate, after R2 and the migration runbook (D3).

## Repo setup for the swarm

Phase 0 adds the plan, the project rules and six agent definitions to the repo. After that, each phase starts with a single command.

**1. Clone and branch** (in Ubuntu):

```bash
cd ~/code && git clone git@github.com:XMindware/webroster-adms-server.git && cd webroster-adms-server
git checkout staging && git checkout -b chore/agent-setup
```

**2. PHP 8.2 and 8.4 side by side**, so agents can run tests on both during the upgrade:

```bash
sudo add-apt-repository -y ppa:ondrej/php && sudo apt update
sudo apt install -y php8.2-cli php8.4-cli php8.2-{mbstring,xml,sqlite3,mysql,curl,zip,bcmath,intl} php8.4-{mbstring,xml,sqlite3,mysql,curl,zip,bcmath,intl} composer
composer install && cp .env.example .env && php artisan key:generate
vendor/bin/phpunit   # baseline: should be green before any agent starts
```

**3. Ruflo:** `npx ruflo@latest init`, with the same choices as in ruflo-lab. Commit `.claude/`, `CLAUDE.md` and `.mcp.json`; add `.claude-flow/data/` and `.claude-flow/logs/` to `.gitignore`.

**4. Project rules.** Append to the generated `CLAUDE.md`:

```markdown
# webroster-adms-server
Laravel server for ZKTeco ADMS PUSH clocks, synced with WebRoster per oficina/empresa.
The plan is in docs/plan.md. Work only on the phase and task you are given.

## Commands
- Tests: vendor/bin/phpunit   (also run with php8.4 during the upgrade)
- Format: vendor/bin/pint   Static analysis: vendor/bin/phpstan analyse

## Rules
- /iclock/* responses are a device contract: change them only with a contract test.
- Never log request bodies, biometric templates, tokens or API keys.
- Every change needs tests; security fixes start with a failing test.
- No state-changing GET routes. No unescaped {!! !!} output of user or device data.
- Frontend assets go through Vite; no new CDN tags.
- Update the docs your change affects in the same PR.
- Branch from staging, one task per branch, PR back to staging. Never push to main.
```

**5. Agent definitions** in `.claude/agents/`, one Markdown file each:

| File | Focus | Can edit |
| --- | --- | --- |
| `architect.md` | ADRs, upgrade path, module boundaries, PR review | `docs/adr/`, `docs/architecture.md` |
| `security-auditor.md` | Findings S1–S13, threat model, sign-off | Tests and `docs/security.md` only |
| `backend-coder.md` | Implement backlog items | `app/`, `routes/`, `config/`, `database/` |
| `test-engineer.md` | Contract, characterization and access tests; CI | `tests/`, `.github/workflows/` |
| `frontend-designer.md` | Audit, tokens, components, screens | `resources/` |
| `docs-writer.md` | Docs set; docs check on every PR | `docs/`, `README.md`, `CHANGELOG.md` |

Example, `.claude/agents/security-auditor.md`:

```markdown
---
name: security-auditor
description: Reviews webroster-adms-server for security issues. Use for any change to routes, auth, /iclock endpoints or biometric data.
---
You are the security auditor for a Laravel server that stores biometric templates.
For each finding in docs/plan.md (S1-S13): confirm it in the code, write a failing
regression test, and hand the fix to backend-coder. Review PRs that touch routes,
middleware, AuthController, iclockController or biometric models, and reply
APPROVE or BLOCK with reasons. Do not edit app code yourself.
```

The example lists only S1–S13; the backlog checklists in this plan (S, N, R, T and D items) are the source of truth for what each agent works on.

**6. Run a phase.** Commit this plan as `docs/plan.md`, then start the phase with a queen-led swarm:

```bash
npx ruflo@latest swarm init --topology hierarchical --max-agents 6
npx claude-flow hive-mind spawn "Phase 1 of docs/plan.md: fix S1, S2, S3, S5, S6, S8, S9, S12. Tests first, one branch per finding, security-auditor must approve each PR." --claude
```

This command predates the audit of `main`; Phase 1 now also covers the N, R, T and D items its gate names (see the backlog checklists, which are the source of truth).

For parallel coders, give each its own worktree: `git worktree add ../wr-s2 -b fix/s2-device-auth staging`.

**Guardrails:** keep Claude Code's sandbox on; never give agents production credentials, the production database or SSH access; agents open PRs, you merge.

## Risks and open questions

The biggest risk is breaking clocks in the field. Every change on the device path ships behind contract tests and a staged rollout.

| Risk | Mitigation |
| --- | --- |
| The upgrade or refactor changes a device response and some firmware stops syncing | Byte-exact contract tests from real payloads; roll out to a few serials first, the same way `ADMS_PUSH_PROT_VER_DEVICES` already canaries protocol changes |
| Enforcing registered serials (S2) locks out legitimate clocks | Before enforcing, export the `devices` table, confirm every live serial with you, and run in log-only mode for a week |
| Agents make plausible but wrong changes in code they don't understand | Small PRs, tests first, architect and security review, you merge |
| Secrets or biometric data reach the agents | No production `.env`, database dumps or log files in the repo or the sandbox; fixtures use fake templates |
| Plan usage limits slow the swarm | Max 6 agents; run phases one after another, not all at once |
| A migration on a large table (`attendances`) blocks punch uploads while it runs | Large-table runbook (D3); migrations before code; rollback by redeploying older code, not by `down()` (R2) |
| Changes reach `main` without the review pipeline again (as #110–#118 did) | All work goes through `staging` PRs; you pause direct merges to `main` (open question) |

**Open questions for you:**

- [ ] Which clock models and firmware / push versions are in the field, and is there a staging server with real clocks?
- [ ] Who uses the admin UI, and which roles do they need?
- [ ] Does anyone rely on public sign-up today?
- [ ] Is the Indonesian translation needed, or is it left over from the upstream project?
- [ ] Where does production run (Docker on a VPS, shared hosting...), and who deploys?
- [ ] What retention period and consent rules apply to biometric data for your clients? Biometrics are sensitive personal data; confirm obligations under Mexican data-protection law with counsel.

**Open questions from the audit of `main` at `df64b3b`:**

- [ ] Has the BIGINT migration on `attendances.employee_id` already run in production, and how many rows does `attendances` have? (R1)
- [ ] Do you approve a one-serial canary before any `employees:dedupe-pins --apply` beyond that device? (R6)
- [ ] Should "fix check-in" send WebRoster the terminal's time or the server's receive time? (R11)
- [ ] Will you pause direct merges to `main` until `staging` matches it and Phase 1 is done? (Phase 1a)
- [ ] Do the device-admin actions (empresa API and web) stay live before N1 and N2 are fixed, or are they turned off until then? (N1, N2)
- [ ] Does a merge to `staging` auto-deploy a server that runs migrations? (R1, D3)
- [ ] What is the new target date for the PHP 8.4 + Laravel 13 deploy, given that PHP 8.2 security support ends Dec 31, 2026? (Phase 2 gate)

## Sources

- [XMindware/webroster-adms-server](https://github.com/XMindware/webroster-adms-server): code audited at commit b08144e, and `main` re-audited at df64b3b on Dec 31, 2026
- [Laravel release notes: support policy](https://laravel.com/framework/docs/12.x/releases): Laravel 10 security fixes ended February 4, 2025
- [Laravel News: Laravel release cycle](https://laravel-news.com/laravel-release-process): Laravel 13 released March 17, 2026; requires PHP 8.3+
- [HeroDevs: PHP end-of-life dates](https://www.herodevs.com/blog-posts/php-end-of-life-dates-support-timeline-for-every-version-2026): PHP 8.2 end of life December 31, 2026
- [Zend: PHP versions](https://zend.com/resources/php-versions): PHP 8.4 supported until December 31, 2028
