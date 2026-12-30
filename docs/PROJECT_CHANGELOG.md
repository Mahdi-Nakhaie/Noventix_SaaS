# Noventix — Project Changelog

This is the single permanent history document for Noventix. Entries are append-only:
a later correction is added as a dated correction entry instead of rewriting an
earlier one.

## Versioning convention (verified state)

At the time of writing (2026-12-27, branch `dev`, 649 commits) the repository has:

- no Git tags (`git tag` is empty),
- no application version constant or `VERSION` file in `src/` or `config/`,
- no release artifacts that establish a version numbering scheme,
- no earlier changelog file.

Version `1.0.0` and any history before the first recorded task therefore cannot be
verified from the repository and is marked **unverified / undocumented** below. Until
a verifiable convention exists, entries are identified by date, task identifier and
the Git commit that implemented them, not by invented application version numbers.
Database migration numbers are independent of any application version.

## [Unverified / undocumented baseline] — before 2026-12-27

- The repository history starts on 2026-09-29 with the commits that added the
  Noventix SaaS platform (public site, panels and PHP backend), curriculum,
  gamification, support, content and settings modules. No version tag, release
  note or changelog exists for this period; features and dates in this period are
  not itemised here to avoid unverifiable claims.
- Verified facts that can be checked in Git: the `dev` branch holds 649 commits up
  to `7cae130` (2026-12-27), and the database has versioned SQLite/MySQL migrations
  up to `047` before Task 00-A.

## 2026-12-27 — Task 00-A — B2B data model and database foundation

Commit: `5cf46d4` — "Add B2B organization data foundation and migration 048" (branch
`dev`, pushed `7cae130..5cf46d4`).

Added:

- B2B organization data foundation: 16 tables (`organizations`,
  `organization_memberships`, `organization_invitations`, `organization_roles`,
  `organization_permissions`, `organization_role_permissions`,
  `organization_teams`, `organization_team_members`, `organization_plans`,
  `organization_plan_features`, `organization_subscriptions`,
  `organization_entitlements`, `organization_usage`, `organization_orders`,
  `organization_payments`, `organization_audit_logs`) with tenant `organization_id`,
  composite foreign keys, unique constraints, CHECK constraints and indexes.
- Migration `048_organizations_b2b_foundation.sqlite.sql` and
  `048_organizations_b2b_foundation.mysql.sql`; both table sets also added to
  `database/schema.sqlite.sql` and `database/schema.mysql.sql`. Migration 048 is
  additive and idempotent (seeds use `INSERT OR IGNORE` / `INSERT IGNORE`).
- Seed catalogue: plans `free` (3 employees, 50 code executions per 180 minutes) and
  `pro` (configurable capacities, 2000 code executions per 180 minutes, feature keys
  `data_tools`, `chart_tools`, `ready_made_tools`, `automation`); 13 permission keys
  in `organization_permissions`. AI Tutor and AI Debugger are not defined for B2B.
- `database/connection.php`: runs migration 048 with a completion marker.
- Documentation: `docs/b2b-data-model.md` (ERD, tables, cardinalities, FK and
  tenancy strategy).
- Tests: `tools/test_b2b_foundation.py` (16 tests) and `tools/test_core_schema.py`
  table count updated from 70 to 86.

Security / integrity:

- Tenant data isolated by `organization_id` and composite FKs; financial and
  historical rows use `NO ACTION`/`RESTRICT` deletion; the only `CASCADE` is on
  catalogue link rows (`organization_plan_features`, `organization_role_permissions`).
- Existing `users`, authentication, payment tables and B2C data unchanged; no FK was
  added from existing tables to the new tables.

Tests actually run (from the Task 00-A report, 2026-12-27):

- `python3 -m unittest tools.test_b2b_foundation` → 16 tests passed.
- `tools/test_core_schema.py` → table-count test passed; one pre-existing failure
  (`test_activities_migration_preserves_legacy_events_and_is_repeatable`,
  "no such column: event_name") reproduces on the base commit and is unrelated.
- PHP migration executed against a copy of the production database on the server:
  `php -l` clean, 16 tables created, 2 plans and 13 permissions seeded,
  `PRAGMA foreign_key_check` empty, `integrity_check` = ok, B2C table counts
  unchanged before and after.

Deployment:

- Deployed to production on 2026-12-27 09:45:40 by copying the changed files into
  `/var/www/noventix`, `php -l`, `php-fpm8.2 -t`, and `systemctl reload php8.2-fpm`.
- Backup before deployment: `/var/backups/noventix/b2b-00a-20261227094528/`
  (`noventix.sqlite` with verified SHA-256, `integrity_check=ok`, and
  `pre-files.tar.gz`).
- Migration applied in production: `048_organizations_b2b_foundation.sqlite.sql`
  (SQLite). Post-deploy state verified: 16 `organization%` tables,
  `organization_plans=2`, `organization_permissions=13`, `users=8`,
  `payment_orders=22`, `subscriptions=5`, `integrity_check=ok`.
- Known limitation: the production server has no MySQL, so the MySQL variant was
  verified statically (parity tests) only.

## 2026-12-27 — Task 00-B — B2B backend foundation

Status at the time of this entry: implementation and tests complete on branch `dev`;
**not committed and not deployed** (see "Deployment" below).

Added:

- `src/b2b_common.php` — `B2BError`, transaction helper (joins an outer transaction,
  retries `busy` up to three times), validation/normalisation helpers, permission
  catalogue loader, safe JSON encoder.
- `src/b2b_context.php` — fail-closed organization context from the session user and
  the path organization id (validated active membership and role), tenant-scoped row
  lookups, writable-status guard (`pending`, `active`).
- `src/b2b_authorization.php` — permission-based RBAC (`b2b_authorization_can` /
  `_require`), privilege-escalation guard (`b2b_authorization_assert_subset`), role
  listing/get/create/permission update, default system-role provisioning template
  (Owner, Admin, Learning Manager, Employee).
- `src/b2b_audit.php` — audit writer with sensitive-key scrubbing, formatter and
  paginated list.
- `src/b2b_organizations.php` — transactional organization creation (roles + owner
  membership), list for user, get, protected-field update, status transitions,
  ownership transfer.
- `src/b2b_memberships.php` — member list/get, status transitions, role assignment,
  owner/self protections.
- `src/b2b_invitations.php` — secure token (32 random bytes, SHA-256 stored), create,
  list, revoke, atomic accept with expiry/revocation/reuse/recipient checks.
- `src/b2b_api.php` — JSON API contract (`/api/b2b/...`), request guard, error
  mapping (401/403/404/405/409/413/422/500 without internal detail).
- `src/app.php` and `src/router.php` — load the modules and dispatch `api/b2b*`
  POSTs after the existing `validate_csrf()`; GET reads in the router.
- `tools/tests/tests-b2b-backend.php` registered in `tools/tests/run.sh` as
  `b2b-backend` (database variable `B2B_DB`).
- Documentation: `docs/b2b-backend.md`.

Modified: none of the B2C features. No database migration was added; the review of
migration 048 found no schema defect that requires one.

Security:

- Tenant isolation enforced server-side; foreign-tenant rows answer 404.
- Invitation tokens stored only as SHA-256; the raw token is returned once at
  creation. Acceptance is a conditional, single-transaction update, safe against
  concurrent acceptance.
- Owner role is reserved to ownership transfer; system roles are protected from
  permission edits; an actor cannot grant permissions they do not hold.
- Permission set is read from the database on every request (no stale cache).
- Audit rows are written inside the business transaction and fail the operation if
  they fail; secret-like metadata keys are dropped.
- Parameterised SQL everywhere; protected columns rejected with 422.

Tests actually run (on a temporary copy on the server, fresh SQLite database; 2026-12-27):

- `php -l` on all new and changed PHP files → no errors.
- B2B suite (`tools/tests/run.sh` `b2b-backend` / `tests-b2b-backend.php`) →
  536 assertions passed, exit code 0, no warnings.
- Related regression suites: `support`, `payments`, `entitlements`,
  `data-integrity` → all passed.

Deployment:

- Not committed, not pushed, not deployed to production as of this entry. Task 00-B
  section 18 requires production deployment to await a separate plan and explicit
  authorization. No production file or database was touched for 00-B.

Known limitations / deferred work:

- Team services and endpoints (`organization_teams`, `organization_team_members`
  schema exists from 00-A) are deferred to the team task.
- No invitation delivery (email/SMS) and no frontend for invitations, dashboards,
  role management or checkout.
- Expired invitations are rejected at read/accept time; the `expired` status is not
  written to the table yet (scheduled cleanup is deferred).
- Subscription, order, payment and usage services are not implemented in 00-B.

## 2026-12-27 — Task 00-C — B2B team management, invitation delivery and backend completion

Commits (branch `dev`):

- `6d2a3df` — "Add B2B team service, invitation delivery boundary and persistent expiration"
- `3f763d9` — "Cover B2B teams, invitation delivery and expiration lifecycle in the backend suite"
- Documentation commit for this entry: the commit that added this section to
  `docs/PROJECT_CHANGELOG.md` and updated `docs/b2b-backend.md`.

Status at the time of this entry: implemented, tested and committed on `dev`.
Merge into `main` and production deployment are recorded in the separate
deployment record entry appended after they were executed (append-only history;
see the deployment record below for the deployed commit, backup and smoke test
results).

Added:

- `src/b2b_teams.php` — team service on the existing `organization_teams` and
  `organization_team_members` tables: create, list, get, update (`name`,
  `description`), status (`active` ↔ `archived`), add member (active membership
  of the same organization only), remove member (row kept as `removed` with
  `removed_at`, history preserved; re-adding reuses the row), assign/change
  manager (active membership of the same organization), duplicate prevention,
  `b2b_teams_on_membership_removed()` called inside the membership removal
  transaction to release team memberships and clear manager references.
- `src/b2b_invitation_delivery.php` — configurable provider boundary: channel
  from recipient (`phone` → `sms`, `email` → `email`), SMS.ir via the existing
  `SMSIR_API_KEY` plus `INVITATION_SMS_TEMPLATE_ID` and
  `INVITATION_SMS_PARAMETER` (default `Token`) read through `config_value()`,
  safe disabled behaviour (`not_configured`) when not configured, optional test
  seam `$GLOBALS['b2b_invitation_transport']`.
- Invitation delivery integrated into create and retry
  (`b2b_invitation_attach_delivery`, `b2b_invitation_attempt_delivery`), run
  after the invitation transaction commits.
- Persistent lazy expiration (`b2b_invitation_expire_due`): overdue `pending`
  invitations move to `expired` in a conditional transaction with an
  `invitation.expired` audit row (`system` actor); no scheduler or worker.
- Retry endpoint `POST api/b2b/organizations/{id}/invitations/{invitationId}/deliver`:
  rotates the token on the same pending row (old token stops working, no second
  invitation is created) and re-delivers.
- Team endpoints under `/api/b2b/organizations/{id}/teams...` (list, create,
  get, update, status, manager, members list/add, member remove) — see
  `docs/b2b-backend.md`.
- Audit events: `team.created`, `team.updated`, `team.archived`,
  `team.activated`, `team.member_added`, `team.member_removed`,
  `team.manager_assigned`, `team.manager_changed`, `team.manager_cleared`,
  `invitation.expired`, `invitation.delivery_attempted`,
  `invitation.delivery_failed`.

Modified:

- `src/b2b_invitations.php` — lazy expiration invoked from list/create/accept/
  retry; delivery attachment and attempt; an invitation addressed by
  `invited_user_id` reports `{"channel":null,"status":"not_applicable","reason":"no_recipient"}`
  and writes no delivery audit row.
- `src/b2b_memberships.php` — removal from an organization releases team
  memberships and manager references in the same transaction.
- `src/b2b_api.php` — team routes and invitation deliver route.
- `tools/tests/tests-b2b-backend.php` — team, tenant, delivery, expiration and
  audit coverage.

Database:

- No migration in Task 00-C. Migration 048 already contains the team tables,
  composite foreign keys and the `teams.view` / `teams.manage` permission keys
  and their system-role grants. No schema defect required a change; 048 was not
  modified.

RBAC:

- Team operations reuse the database-driven permission catalogue:
  `teams.view` for reads, `teams.manage` for writes. Owner and Admin hold both;
  Learning Manager and Employee hold only `teams.view`. No second authorization
  mechanism was introduced.

Security:

- Every team lookup is tenant-scoped by `organization_id`; foreign-tenant team,
  membership or manager ids answer 404, and the composite FKs remain the second
  database-level guard.
- Team managers must be active memberships of the same organization; removing a
  team's manager is refused until the manager is changed; archived teams are
  read-only until reactivated.
- Expiration is enforced by the timestamp inside the guarded acceptance
  `UPDATE`; the persisted `expired` transition is additional state/audit and
  never a security dependency.
- The raw invitation token exists only in memory at creation or token rotation;
  it is never stored, never logged and never written into audit metadata. The
  token digest is also excluded from audit metadata and public responses.
- Delivery failures do not roll back or alter the stored invitation and never
  mark it accepted; delivery audit write failures are logged, not silent.

Tests actually run (temporary copy on the server, fresh SQLite database; 2026-12-27):

- `php -l` on all new and changed PHP files → no syntax errors.
- B2B suite (`tools/tests/tests-b2b-backend.php`) → 816 assertions passed, exit
  code 0, no PHP warnings/notices.
- Focused regression suites previously exercised for 00-B (`support`, `payments`,
  `entitlements`, `data-integrity`) were not rerun in 00-C because no shared
  B2C file was modified; the suite includes the existing 00-B assertions.

Deployment:

- See the "Task 00-C deployment record" entry below.

Known limitations:

- Email delivery has no provider in the application and reports
  `not_configured`; SMS delivery requires SMS.ir credentials and an approved
  invitation template id in the environment.
- Expiration is persisted lazily on read/write; there is no scheduled sweeper.
- No frontend for teams, invitations, dashboards or checkout in this task.

Rollback considerations:

- No database migration was introduced, so rolling back is a code-only operation:
  restore the previous `src/b2b_*.php` files (and the B2B API dispatch) from the
  release before this one. Rows created in `organization_teams`,
  `organization_team_members` and audit rows are additive and remain valid under
  the previous code; no destructive change was made.

## 2026-12-27 — Task 00-C — Deployment record (Production)

Append-only record written after the release was executed; the task entry above
is left unchanged.

Release identity:

- Merged and deployed commit: `b77c15e` — "Merge branch 'dev' into main: Task
  00-C B2B backend completion" (`main`, pushed to `github/main`).
- `dev` head at merge time: `15524ae`; the trees of `dev` and `main` were
  identical at the merge.
- Task commits included in the release: `6d2a3df` (code), `3f763d9` (tests),
  `15524ae` (docs). Task 00-A (`5cf46d4`, migration 048) was already deployed.
- This deployment record itself is a documentation-only change; it does not
  alter deployed code and is recorded in a later docs commit on `dev`/`main`.

Preflight (2026-12-27, ~11:15 server time):

- PHP 8.2.35; `php8.2-fpm` active; sufficient free disk space.
- Active database: SQLite at `/var/www/noventix/storage/noventix.sqlite`.
  Migration 048 confirmed by its marker: 16 `organization%` tables,
  `organization_plans=2`, `organization_permissions=13`;
  `organization_invitations` and `organization_teams` had 0 rows.
- No environment variable or secret change was required. The SMS.ir invitation
  variables remain unset in production, so SMS delivery reports
  `not_configured` and stays disabled.

Backup:

- Database-consistent SQLite backup made with `sqlite3 .backup` (not a plain
  copy of a live file): `/var/backups/noventix/b2b-00c-20261227111555/noventix.sqlite`
  (sha256 `3365c318657ad45fa486bbc57de459641c1e0fd54dab8c63ef1d209574d9cb96`,
  `PRAGMA integrity_check` = ok).
- Pre-deployment copies of the three existing files that were replaced
  (`src/app.php`, `src/router.php`, `tools/tests/run.sh`) are in `replaced/`
  inside the same backup directory. The other 15 deployed files did not exist
  on the server before (Task 00-B had not been deployed).

Database migration:

- None. Task 00-C introduced no migration; migration 048 was already applied
  and was preserved unchanged.

Code deployment:

- 18 files copied from the verified `main` tree (`b77c15e`) into
  `/var/www/noventix` using per-file temp file + `mv` (no partially written
  file exposed): 10 `src/b2b_*.php`, `src/app.php`, `src/router.php`,
  `docs/b2b-backend.md`, `docs/PROJECT_CHANGELOG.md`,
  `tools/tests/run.sh`, `tools/tests/tests-b2b-backend.php`,
  `tools/test_core_schema.py`, `tools/test_b2b_foundation.py`.
  Environment files, uploads and storage were not touched.
- `sha256sum` of all 18 deployed files equals the `b77c15e` tree (verified
  after deployment).
- `php -l` on all changed PHP files: no syntax errors.
- `php-fpm8.2 -t` clean; `systemctl reload php8.2-fpm` executed; service active.

Post-deployment verification:

- `https://noventix.ir/` → 200; `/login` → 200; `/courses` → 200; `/dashboard`
  → 303 (login redirect, expected for an unauthenticated request).
- `GET /api/b2b/organizations` → 401 `auth_required`; `GET /api/b2b/nope` →
  404; `POST /api/b2b/...` without CSRF → 419 `csrf_invalid`.
- `PRAGMA integrity_check` on the production database = `ok`.
- B2B suite re-run against `/var/www/noventix` with a temporary database: 816
  assertions passed, exit code 0 (`B2B BACKEND SUITE PASSED`).
- Nginx, PHP and application logs: no new critical errors. One `warning` line
  (invitation delivery transport error, from the CLI test run) had been written
  to `storage/logs/app-2026-12-27.log` by the root CLI; that test artifact was
  removed. Temporary verification directories on the server were removed.
- Live team/invitation end-to-end on production was not performed: production
  has no organization rows and creating test organizations/customers or sending
  invitations was intentionally avoided.

Rollback readiness:

- Code-only rollback: restore `src/app.php`, `src/router.php` and
  `tools/tests/run.sh` from the backup `replaced/` directory, and remove the
  newly added `src/b2b_*.php`, docs and test files. No migration was applied by
  this task, so no database restore is needed; rows created after deployment
  (none at recording time) remain valid under the previous code.
- The database backup above is an additional safety copy. It must not be
  restored over the live database while newer production writes have occurred.

Known limitations (unchanged from the task entry):

- SMS delivery needs `SMSIR_API_KEY` plus `INVITATION_SMS_TEMPLATE_ID` (and
  optionally `INVITATION_SMS_PARAMETER`); email delivery is `not_configured`.
- Expiration state is persisted lazily on read/write; there is no scheduler.
- No frontend for teams, invitations, dashboards or checkout in this phase.

## 2026-12-27 — Task 01 — B2B website integration (navigation and home page section)

Commit: `6acb4a9` — "Integrate the B2B «سازمانی» entry into the header nav and the
home page section" (branch `dev`). Documentation commit for this entry: the commit
that added this section to `docs/PROJECT_CHANGELOG.md`.

Status at the time of this entry: implemented, tested and committed on `dev`.
Merge into `main` and production deployment are recorded in the separate
deployment record entry appended after they were executed (append-only history).

Added:

- Main navigation entry «سازمانی» in both header arrays (`$mainNav` and
  `$mobileNav`) in `src/views.php`, placed after «دوره‌ها» and before
  «مقاله‌ها». It links to the home page anchor `#business` (`/#business`); no
  new route and no new router was added. Every existing navigation entry is
  unchanged.
- Home page section `#business` in `page_landing()` (after the projects section
  and before the testimonials): section label «راهکار سازمانی», an `h2.lp__title`
  with `id="lp-business-title"`, a short paragraph, four benefit points grounded
  in built capabilities (structured lesson paths, interactive exercises and
  practical projects, organization-level management of members/teams/roles,
  progress tracking based on real projects and lesson exams), one primary CTA
  «آشنایی با راهکار سازمانی» linking to the existing `/contact` route, and a
  side panel composed of the existing `.lp-mini` / `.lp-timeline` / `.pill`
  primitives. No AI Tutor, AI Debugger, Revit/AutoCAD or other unimplemented
  capability is claimed.
- Styles `.lp-org*` in `public/assets/landing.css` built only from existing
  tokens (`--brand`, `--brand-line`, `--brand-soft`, `--gold`, `--ink`,
  `--ink-2`, `--text-body-size`, `--text-body-lg-size`, `--line-height-body`,
  `--line-height-h6`, `--font-weight-bold`, `--letter-spacing-normal`). The
  anchor carries `scroll-margin-block-start` so it clears the sticky header.
  Responsive rules reuse the existing 960px and 640px breakpoints.

Modified:

- `src/views.php` — asset versions bumped: `landing.css?v=29` and
  `header.css?v=11`.
- `public/assets/header.css` — within the existing 1181–1640px media query the
  nav gap and link padding are slightly tightened so eight nav entries plus the
  action buttons keep their grid columns.
- `tools/tests/tests-landing-sections.php` — stylesheet version expectation
  updated and twelve assertions added for the navigation entry, the `#business`
  section, the CTA target, the benefit count, the absence of unimplemented
  claims, the anchor offset and the 960px stacking rule.

Design system:

- No new tokens, no parallel token set and no new navigation/button/card
  component. The section label reuses the existing `.lp-diff__kicker` class.
  The CTA reuses `.lp__btn--primary`.

Database:

- None. No migration was added or changed.

Frontend and routing:

- No new route, no router change. The `#business` anchor is rendered on `/`
  only; the nav entry resolves to `/#business`. The CTA resolves to `/contact`,
  which is an existing public route.

Security:

- No authentication or API behavior changed. No internal API endpoint is linked
  from the public navigation. The section uses escaped output (`h()`) for every
  dynamic string.

Tests actually run (staging copy on the server, 2026-12-27):

- `php -l src/views.php` and `php -l tools/tests/tests-landing-sections.php` →
  no syntax errors.
- `bash tools/tests/run.sh landing-sections` → 32 passed, 0 failed.
- `bash tools/tests/run.sh responsive` → 692 passed, 0 failed.
- `bash tools/tests/run.sh cart-checkout` → 55 passed, 0 failed.
- `bash tools/tests/run.sh b2b-backend` → passed (run before the final class
  cleanup; the cleanup touched only landing section styles and markup).
- `courses-page` → 1 pre-existing failure unrelated to this task: the test
  expects `font-size: 1rem` on `.courses-featured__all.lp__btn`, while both the
  previous release and production use `var(--text-body-lg-size)`. Not changed
  here.

Verification limits:

- No browser-based visual verification was performed (browser automation is not
  available). Responsive, markup and cascade checks are static/PHP-driven, plus
  HTTP responses after deployment.

Deployment:

- See the "Task 01 deployment record (Production)" entry below.

Known limitations:

- The dedicated Business landing page is Task 02; the navigation entry and CTA
  currently point at the home page anchor and the contact page.
- Organization signup, pricing, dashboard and employee-management UI do not
  exist yet and are not referenced by the section.
- The invitation backend added in Task 00-C is untouched by this task.

Rollback considerations:

- Front-end only: restore `src/views.php`, `public/assets/landing.css` and
  `public/assets/header.css` from the previous release. No database change and
  no migration to roll back.

## 2026-12-27 — Task 01 — Deployment record (Production)

Append-only record written after the release was executed; the task entry above
is left unchanged.

Release identity:

- Merged and deployed commit: `0bc02df` — "Merge branch 'dev' into main: Task 01
  B2B website integration" (`main`, pushed to `github/main`).
- `dev` head at merge time: `eb0d46d`; the trees of `dev` and `main` were
  identical at the merge.
- Task commits included in the release: `6acb4a9` (navigation entry, home page
  `#business` section, styles, tests) and `eb0d46d` (this changelog task entry).
- This deployment record itself is a documentation-only change; it does not
  alter deployed code and is recorded in a later docs commit on `dev`/`main`.

Preflight (2026-12-27, ~11:49 server time):

- PHP 8.2.35; `php8.2-fpm` active; free disk space sufficient (24 GB free).
- Production files for every path Task 01 changes matched the previous release
  commit `7ef48a1` exactly (sha256), so the deployed base was consistent:
  `src/views.php`, `public/assets/landing.css`, `public/assets/header.css`,
  `tools/tests/tests-landing-sections.php`, `docs/PROJECT_CHANGELOG.md`.
- Active database: SQLite at `/var/www/noventix/storage/noventix.sqlite`
  (9,261,056 bytes), `PRAGMA quick_check` = ok; 16 `organization%` tables,
  `organization_plans=2`, `organization_permissions=13`, `organizations=0`.
- No environment variable or secret change was required. Uploads, storage and
  environment files were not touched.

Backup:

- Database-consistent SQLite backup made with `sqlite3 .backup` (not a plain
  copy of a live file):
  `/var/backups/noventix/task-01-20261227114933/noventix.sqlite`
  (sha256 `3365c318657ad45fa486bbc57de459641c1e0fd54dab8c63ef1d209574d9cb96`,
  `PRAGMA integrity_check` = ok).
- Pre-deployment copies of the five replaced files are in `replaced/` inside
  the same backup directory (ownership and permissions preserved with `cp -a`).

Database migration:

- None. Task 01 introduced no migration and none was run.

Code deployment:

- Five files copied from the verified `main` tree (`0bc02df`) into
  `/var/www/noventix` using per-file temp file + `mv` (no partially written
  file exposed), preserving each file's owner and mode:
  `src/views.php`, `public/assets/landing.css`, `public/assets/header.css`,
  `tools/tests/tests-landing-sections.php`, `docs/PROJECT_CHANGELOG.md`.
- `sha256sum` of all five deployed files equals the `0bc02df` tree (verified
  after deployment, before and after the deploy).
- `php -l` on both changed PHP files: no syntax errors.
- `php-fpm8.2 -t` clean; `systemctl reload php8.2-fpm` executed; service active.

Post-deployment verification:

- `https://noventix.ir/` → 200; `/login` → 200; `/courses` → 200; `/contact` →
  200.
- Homepage HTML contains the «سازمانی» navigation entry twice (desktop and
  mobile nav) linking to `/#business`, the rendered `id="business"` section, the
  CTA link `/contact` with the label «آشنایی با راهکار سازمانی», and the bumped
  asset versions `landing.css?v=29` and `header.css?v=11`.
- Assets served: `GET /assets/landing.css?v=29` → 200 (136,471 bytes);
  `GET /assets/header.css?v=11` → 200 (4,389 bytes).
- `tools/tests/tests-landing-sections.php` run against `/var/www/noventix` with
  a throwaway database: 32 passed, 0 failed, exit 0.
- Production database unchanged by the deployment: `PRAGMA integrity_check` =
  ok; file size/timestamp unchanged.
- PHP-FPM journal after reload shows only the expected reload/usage notices; no
  new application errors; the newest application log file is empty.
- Temporary staging and verification directories on the server were removed.

Rollback readiness:

- Code-only rollback: restore `src/views.php`, `public/assets/landing.css`,
  `public/assets/header.css`, `tools/tests/tests-landing-sections.php` and
  `docs/PROJECT_CHANGELOG.md` from
  `/var/backups/noventix/task-01-20261227114933/replaced/`, then reload
  `php8.2-fpm` if needed. No migration was applied, so no database restore is
  needed; the database backup is an additional safety copy and must not be
  restored over the live database while newer production writes have occurred.

Known limitations (unchanged from the task entry):

- The dedicated Business landing page is Task 02; the navigation entry and CTA
  currently point at the home page anchor and the contact page.
- No browser-based visual verification was performed (browser automation is not
  available in this environment); responsive, markup and cascade checks are
  static/PHP-driven plus the HTTP responses above.
- No frontend for organizations, teams, invitations, dashboards or checkout was
  added in this task.

## 2026-12-27 — Task 01-B — «سازمانی» section redesign (winding path and detail box)

Commit: `854910c` — "Redesign the B2B «سازمانی» section into a winding path of
icon steps with a detail box" (branch `dev`). Documentation commit for this
entry: the commit that added this section to `docs/PROJECT_CHANGELOG.md`.

Status at the time of this entry: implemented, tested and committed on `dev`.
Merge into `main` and production deployment are recorded in a separate
deployment record entry appended after they were executed.

Changed:

- `src/views.php` — the `#business` section head is now centred
  (`.lp__head.lp__head--center`); the section label above the title was removed
  from this section. The «سازمان فعال است» status card and the «تیم هوش
  مصنوعی» role pill were removed. The old copy/perks/card columns were
  replaced by a two-column grid (`div.lp-org__grid[data-org]`): the detail box
  on the right (`div.lp-org__panel[aria-live="polite"]` holding four
  `div.lp-org__detail[data-org-panel]` blocks, each with an `h3`, a paragraph
  and the single primary CTA «آشنایی با راهکار سازمانی» → `/contact`) and on
  the left the four benefits on a winding path (`ol.lp-org__path` with four
  `li.lp-org__node`, each a `button.lp-org__step[data-org-step]` carrying a
  circular `.lp-org__badge` with an inline 24×24 stroke icon and the step
  title). The first panel is open and the first step is active in the
  server-rendered markup.
- `public/assets/landing.css` — new `.lp-org*` rules replacing the old
  `.lp-org__copy`, `__perks`, `__perk`, `__mark`, `__actions`, `__card` and
  `__roles` rules: the path uses alternating inline offsets with a dotted curve
  drawn behind the badge centres; the badge is a circular brand-tinted button
  state with hover/active/focus-visible treatment; the detail title uses
  `--text-h3-size` and the description uses `--text-body-lg-size` (16px), both
  with their line-height tokens. The existing 960px stacking and 640px rules
  were updated for the new classes.
- `public/assets/landing.js` — a `[data-org]` handler: clicking, focusing or
  hovering a `[data-org-step]` button toggles `hidden` on the matching
  `[data-org-panel]`, updates `is-active` and `aria-pressed`. Without JS the
  first detail box remains visible.
- `src/views.php` — asset versions bumped: `landing.css?v=30`,
  `landing.js?v=9`.
- `tools/tests/tests-landing-sections.php` — stylesheet version expectation
  updated; assertions for the old perk class replaced with checks for four
  steps, four detail boxes, the path styles and the 16px description token.

Design system:

- No new tokens and no new component framework; the section reuses existing
  brand/surface/typography tokens and the existing `.lp__btn` primary button
  and `.lp__head--center` heading block.

Verification:

- `php -l src/views.php` on the server: no syntax errors; `node --check
  public/assets/landing.js` passes.
- `tools/tests/run.sh landing-sections` (throwaway database, staging copy):
  35 passed, 0 failed.
- No browser-based visual verification was performed.

## 2026-12-27 — Task 01-B — Deployment record (Production)

Deployed the `main` tree after merging `dev` (merge commit `f2411e7`, code
commit `854910c`) to `/var/www/noventix` on `62.60.191.247`.

Backup:

- SQLite backup via `sqlite3 .backup` to
  `/var/backups/noventix/task-01b-20261227144656/noventix.sqlite`;
  `PRAGMA integrity_check` = `ok`; sha256
  `ea9860a585c99fe0868d6e648dfd4db9e429fcdfef79ebdc25c8e971b8d05af4`.
- Replaced files copied to `/var/backups/noventix/task-01b-20261227144656/replaced/`.

Deployed files (atomic temp + `mv`, ownership and mode preserved):

- `src/views.php`, `public/assets/landing.css`, `public/assets/landing.js`,
  `tools/tests/tests-landing-sections.php`, `docs/PROJECT_CHANGELOG.md`.

Checks:

- `php -l src/views.php`: no syntax errors.
- `php-fpm8.2 -t`: successful; `systemctl reload php8.2-fpm`; service active.

Post-deployment verification:

- `https://noventix.ir/` → 200; `/login` → 200; `/courses` → 200; `/contact` →
  200.
- Home page HTML contains `id="business"` (once), `.lp-org__path`, four
  `data-org-step` and four `data-org-panel` items, the CTA label «آشنایی با
  راهکار سازمانی»، `.lp__head--center`, and the bumped asset versions
  `landing.css?v=30` and `landing.js?v=9`. Inside `#business`, the removed
  `.lp-diff__kicker`, «سازمان فعال است» and «تیم هوش مصنوعی» are absent.
- Assets served: `GET /assets/landing.css?v=30` → 200 (139,379 bytes);
  `GET /assets/landing.js?v=9` → 200 (8,969 bytes).
- `tools/tests/tests-landing-sections.php` run against `/var/www/noventix` with
  a throwaway database: 35 passed, 0 failed.
- Application log for 2026-12-27 shows no new errors around the deployment;
  temporary staging and verification directories on the server were removed.

Rollback readiness:

- Code-only rollback: restore the five files listed above from
  `/var/backups/noventix/task-01b-20261227144656/replaced/`. No migration was
  applied, so no database restore is needed.

## 2026-12-27 — Task 02 — Noventix Business landing page (`/business`)

Commit: `afdfde5` — "Build the Noventix Business landing page at /business with
interactive sections" (branch `dev`). Documentation commit for this entry: the
commit that added this section to `docs/PROJECT_CHANGELOG.md`.

Status at the time of this entry: implemented, tested and committed on `dev`.
Merge into `main` and production deployment are **not** performed yet; the task
requires explicit approval before merging to `main` and deploying.

Added:

- `src/business_views.php` — `page_business()` renders the dedicated B2B landing
  page in ten sections, in this order:
  1. Hero (`.bz-hero`, split layout): `h1` with the message «آموزش کارکنان را از
     مطالعه به اجرا و ارزیابی عملی برسانید», a supporting paragraph, two CTAs
     (`شروع مسیر سازمانی` → `/contact`, `مشاهده تجربه محصول` → `#journey`) and
     a product composition built from the organisation learning-path preview:
     a mock frame (`role="img"` with an aria-label describing the sample data)
     holding the four-session path list (done / current / locked) and a side
     panel with the unlocking rule and three facts.
  2. The problem (`#problem`, tinted): four tab buttons (`data-biz-tab`) with a
     matching detail panel (`role="tabpanel"`, `data-biz-panel`) — training
     without practice, the gap between learning and execution, no clear manager
     view and scattered training/assessment.
  3. Learning journey (`#journey`): a five-step connected path (`ol` with step
     buttons) beside a large independent content panel; step content describes
     the real product flow (define the path, learn, staged exercises, run code,
     assess and view progress).
  4. Manager / employee perspective switcher (`#perspective`, tinted): two role
     tabs switch both a faithful product preview and the explanatory panel.
  5. Practical learning preview (`#learning`): a lesson interface with
     Lesson / Practice / Execution / Evaluation selectable stages; explicitly
     marked as a preview that takes no input.
  6. Cloud workspace showcase (`#workspace`, dark): a large workspace mockup
     (icon rail, file tree, editor, runner/output) with four selectable regions
     that describe each part.
  7. Organisational progress dashboard (`#progress`): a single dashboard
     composition (summary, activity, exercises, assessments, a progress chart)
     labelled `دادهٔ نمونه · Demo`.
  8. Free vs Pro comparison (`#plans`, tinted): a comparison table built from
     the real `plan_limits` / `PLANS` definitions with a caption and a
     keyboard-scrollable region; links go to `/courses#plans` and `/contact`.
  9. FAQ (`#faq`): `<details>` accordion plus matching `FAQPage` JSON-LD.
  10. Final conversion (`#start`, dark): closing composition with
      `شروع مسیر سازمانی` → `/contact` and `مشاهدهٔ دوره‌ها` → `/courses`.
- `public/assets/business.css` — page styles built only on existing design
  tokens (no new tokens, no `!important`), RTL, breakpoints at 1023px, 780px
  and 560px, and a `prefers-reduced-motion` block. The workspace IDE grid uses
  fixed tracks (`2.8rem`, `11rem`) that collapse to `0` at 560px.
- `public/assets/business.js` — ARIA tablists (roving `tabindex`, Arrow /
  Home / End keys), `IntersectionObserver` scroll reveal and the workspace
  region highlight, all scoped to the `.biz` root; without JS the first tab and
  panel stay visible.
- `tools/tests/tests-business-page.php` — 106 assertions covering the sections,
  tablists, real plan rows, honest demo/preview labels, route and asset wiring,
  SEO/sitemap/noindex, navigation and breadcrumb entries, and design-token
  hygiene. Registered in `tools/tests/run.sh` as
  `"business-page|tests-business-page.php|BUSINESS_DB"`.

Modified:

- `src/router.php` — new `business` route rendering `page_business()`.
- `src/app.php` — requires `src/business_views.php`.
- `src/views.php` — `business` loads `landing.css` plus `business.css` and
  `business.js` (cache-busted by file mtime); the header and mobile nav entry
  «سازمانی» now points at the `business` route instead of the home page's
  `#business` anchor. The home page `#business` section itself is unchanged.
- `src/seo.php` — `business` added to `seo_public_path()` (indexable) and
  `seo_routes()` (sitemap).
- `src/breadcrumbs.php` — `business` breadcrumb trail (`Noventix Business`).
- `tools/tests/tests-landing-sections.php` — header assertions updated for the
  route move (`'business'=>'سازمانی'` in both nav arrays, no `#business` entry).

Design system:

- No new design tokens, no parallel component system and no new dependency.
  The page reuses `landing.css` primitives (`.lp__section`, `.lp__btn`,
  `.lp__container`, `.lp__head`, `.lp__title`, `.lp__lede`) and existing
  colour, typography, spacing and radius tokens.

Backend / database:

- No backend endpoint, schema or migration changes. The page reads only the
  existing plan helpers; no B2B data is queried for the public preview.

Verification:

- `php -l` on the server for `src/business_views.php`, `src/app.php`,
  `src/router.php`, `src/views.php`, `src/seo.php`, `src/breadcrumbs.php`,
  `tools/tests/tests-business-page.php` and
  `tools/tests/tests-landing-sections.php`: no syntax errors;
  `node --check public/assets/business.js` passes.
- `tools/tests/run.sh business-page landing-sections` (throwaway database,
  staging copy on the server): `business-page` 126 passed / 0 failed,
  `landing-sections` 35 passed / 0 failed; both suites passed.
- No browser-based visual verification or screenshot review was performed in
  this environment (browser automation is not available here); the visual QA
  step of the task still needs to be done in a browser.

Known limitations:

- Organisation sign-up/purchase flow and the pricing calculator do not exist
  yet (Task 03 / Task 04); CTAs point to `/contact` and `/courses#plans`.
- Visual QA (desktop 1440px, tablet 768px, mobile 390px screenshots) not
  performed.

## 2026-12-27 — Task 02 — Deployment record (Production)

Deployed the `main` tree after merging `dev` (merge commit `f4ee510`, code
commit `afdfde5`) to `/var/www/noventix` on `62.60.191.247`. Pre-deploy
preflight confirmed the live files matched the previous `main` commit `60d7f81`
byte-for-byte (sha256 per file).

Backup:

- SQLite backup via `sqlite3 .backup` to
  `/var/backups/noventix/task-02-20261227163505/noventix.sqlite`;
  `PRAGMA integrity_check` = `ok`; sha256
  `6560a7e892265c0fc1f22fa2cf7a5073015a0aaf6196051d84ecf5511ca79a53`.
- Replaced files copied to `/var/backups/noventix/task-02-20261227163505/replaced/`.

Deployed files (atomic temp + `mv`, ownership and mode preserved; byte-identical
to `main` `f4ee510`):

- New: `src/business_views.php`, `public/assets/business.css`,
  `public/assets/business.js`, `tools/tests/tests-business-page.php`.
- Replaced: `src/app.php`, `src/router.php`, `src/views.php`, `src/seo.php`,
  `src/breadcrumbs.php`, `docs/PROJECT_CHANGELOG.md`, `tools/tests/run.sh`,
  `tools/tests/tests-landing-sections.php`.

Database / environment:

- No migration, schema, environment variable or secret change; SQLite
  `PRAGMA integrity_check` = `ok` after deployment.

Checks:

- `php -l` on all six changed PHP files: no syntax errors.
- `php-fpm8.2 -t`: successful; `systemctl reload php8.2-fpm`; service active.

Post-deployment verification:

- `https://noventix.ir/` → 200; `/login` → 200; `/courses` → 200; `/contact` →
  200; `/business` → 200 and `/business/` → 200 (69,706 bytes);
  `GET /api/b2b/organizations` → 401 `auth_required`.
- `/business` HTML has one `<h1>`, no PHP warning/notice/deprecated output,
  `FAQPage` JSON-LD (1), all section anchors present (`problem`, `journey`,
  `perspective`, `learning`, `workspace`, `progress`, `plans`, `faq`, `start`),
  seven `/contact` links, and assets `business.css?v=1798389320` and
  `business.js?v=1798389320` (both served with 200).
- Home page still contains the `#business` section and two `/business` nav
  links; `sitemap.xml` contains `/business`.
- Application log for 2026-12-27 has only the earlier 12:08Z payments info
  entry; PHP-FPM journal and Nginx log have no new application errors.
  (Pre-existing, unrelated: three orphan `auth_tokens` rows from 2026-11-26 and
  an old Nginx `security.txt` 403 from 11:04.)
- No browser-based visual verification was performed (browser automation is not
  available in this environment); verification is HTTP, HTML and file-hash
  based. Temporary staging directories on the server were removed.

Rollback readiness:

- Code-only rollback: restore the eight replaced files listed above from
  `/var/backups/noventix/task-02-20261227163505/replaced/`. The four new files
  can simply be removed. No migration was applied, so no database restore is
  needed.


## 2026-12-27 — Task 02 follow-up — «سازمانی» section CTA opens the business plans section

Commit: `c6de50e` — "Point the home «سازمانی» section CTA at the business plans section"
(branch `dev`).

Problem: on the home page, the four detail-panel buttons labelled «آشنایی با
راهکار سازمانی» in the `#business` section pointed at `/contact` (`$orgCta =
url('contact')` in `page_landing()`), so clicking them opened the contact form
instead of the organization plans. The header «سازمانی» entry (desktop and
mobile nav) already pointed at `/business`.

Change:

- `src/views.php` — `$orgCta` in the `#business` section now resolves to
  `url('business').'#plans'` (`/business#plans`), so every one of the four CTA
  buttons opens the `/business` landing page's plans section (`id="plans"`,
  `aria-labelledby="bz-plans-title"`). No new route, no router, view or asset
  change; the nav entry stays `/business`.
- `tools/tests/tests-landing-sections.php` — the CTA assertion now checks for
  `href="/business#plans"` instead of `href="/contact"`.

Tests (run on a temporary copy of the deployed tree on the server):

- `php -l src/views.php` and `php -l tools/tests/tests-landing-sections.php`:
  no syntax errors.
- `tools/tests/run.sh landing-sections business-page`: landing-sections 35
  passed / 0 failed; business-page 126 passed / 0 failed.

Deployment: recorded in the deployment entry below.

## 2026-12-27 — Task 02 follow-up — Deployment record (Production)

Deployed the `main` tree after merging `dev` (merge commit `334b047`,
code commit `c6de50e`, changelog commits `96be6b8` and the deploy record
below) to `/var/www/noventix` on `62.60.191.247`. Pre-deploy preflight
confirmed the live files matched the previous `main` commit `3b4a31a`
byte-for-byte (`src/views.php` sha256
`0e01247e8a8863807eb4f4d306e96b5f65abb78e56f517242c9854ce586f8298`).

Backup:

- SQLite backup via `sqlite3 .backup` to
  `/var/backups/noventix/cta-fix-20261227170502/noventix.sqlite`;
  `PRAGMA integrity_check` = `ok`.
- Replaced files copied to
  `/var/backups/noventix/cta-fix-20261227170502/replaced/`.

Deployed files (atomic temp + `mv`, ownership and mode preserved; byte-identical
to `main` `334b047`):

- Replaced: `src/views.php` (sha256
  `a590acc6ac7c44dcc902c565825aec91cc141552ac16b9598cb4a1e4fd4d94ae`),
  `tools/tests/tests-landing-sections.php` (sha256
  `5abe66cc7625a30ea384d0743a84e1eef007ce2378522f2e98cd10b971291e46`),
  `docs/PROJECT_CHANGELOG.md`.

Database / environment:

- No migration, schema, environment variable or secret change.

Checks:

- `php -l` on the changed PHP files: no syntax errors.
- `php-fpm8.2 -t`: successful; `systemctl reload php8.2-fpm`; service active.

Post-deployment verification:

- `https://noventix.ir/` → 200 and all four «آشنایی با راهکار سازمانی» CTA
  buttons now carry `href="/business#plans"`.
- `/business` → 200 and contains `id="plans"`; `/login`, `/courses`, `/contact`
  → 200.
- Application log has no new errors; PHP-FPM journal and Nginx log have no new
  errors. No browser-based visual verification was performed (browser
  automation is not available in this environment); verification is HTTP, HTML
  and file-hash based. Temporary staging directories on the server were removed.

Rollback readiness:

- Code-only rollback: restore the two files in
  `/var/backups/noventix/cta-fix-20261227170502/replaced/`. No migration was
  applied, so no database restore is needed.

## 2026-12-28 — Task 03 — Recovery audit and commercial pricing rules

Recovery audit before this entry: no Task 03 artifact existed in the `dev`
branch or on the server — no pricing migration, no pricing module, no pricing
tests; migration `048` was the last migration in the repository and on
`/var/www/noventix`. The seven Task 03 workstreams were all not started; the
existing plan catalogue (organization_plans, seeded as draft by Task 00-A) was
the only related infrastructure. The single most advanced workstream — plans
and commercial pricing rules — was completed minimally in this entry.

Added:

- `src/b2b_pricing.php` — the approved B2B commercial pricing rules as pure
  data and integer arithmetic (no database access): Free (3 employees, 200 MB
  storage, 50 code executions per 3 hours, price 0) and Pro Base (5,999,000
  Toman/month; 6 employees and 1 manager included; 1 GB storage included;
  2,000 code executions per 3 hours), extra employee 750,000 Toman/month and
  extra manager 1,100,000 Toman/month, maximum capacity 100 employees and 10
  managers, storage packages (1 GB included; 2 GB 550,000; 5 GB 1,250,000;
  10 GB 2,300,000 Toman/month), billing-period discounts (monthly 0%,
  quarterly 5%, annual 10%), and AI Tutor / AI Debugger explicitly excluded.
  `b2b_pricing_quote()` prices a configuration (base + seat add-ons + storage
  package, period subtotal, discount, payable Toman and Rial) and rejects
  invalid selections with `B2BPricingError` carrying stable field codes.
- `tools/tests/tests-b2b-pricing.php` — pure acceptance suite for the approved
  values, the quote arithmetic and the validation boundaries.

Changed:

- `src/app.php` — loads `src/b2b_pricing.php` after the B2B API module.
- `tools/tests/run.sh` — registers the `b2b-pricing` suite.

Tests actually run (on a throwaway copy of the deployed tree on the server,
PHP 8.2.35):

- `php -l` for `src/b2b_pricing.php`, `src/app.php` and
  `tools/tests/tests-b2b-pricing.php`: no syntax errors.
- `APP_ROOT=... php tools/tests/tests-b2b-pricing.php`: 99 passed, 0 failed.
- `tools/tests/run.sh b2b-pricing b2b-backend`: suites passed 2, failed 0.

Not included (remaining Task 03 work): backend pricing/entitlement integration
(persisting quotes, order/subscription wiring), public pricing page UI, pricing
interactions, and documentation of those parts.

Deployment: not deployed to production and not merged into `main` (per the
recovery-task instruction). No migration was created or applied. Committed to
`dev` only.

## 2026-12-29 — Task 03-B — B2B pricing and organization entitlement integration

Compatibility assessment (before any change): the 048 catalogue already carries
the plan, subscription and entitlement tables and can represent the approved
commercial configuration without a structural change. `organization_plans` is a
global catalogue (`free`/`pro`); `organization_subscriptions` stores the
per-purchase capacities (`employee_capacity`, `manager_capacity`,
`storage_bytes`, `code_execution_limit`, `code_execution_window_minutes`) so a
later catalogue edit never rewrites history; `organization_entitlements` stores
feature switches only. The only contradiction was the 048 Free seed, which used
`storage_bytes=0` as a placeholder instead of the approved 200 MB; Pro keeps
NULL capacities by design (chosen at purchase) with the fixed 2,000 executions
per 180 minutes, and neither plan lists AI Tutor or AI Debugger.

Added:

- `src/b2b_entitlements.php` — pure adapter (no database access) between
  `b2b_pricing_quote()` and the 048 tables: plan defaults for the catalogue row,
  a mismatch check against the pricing plan (NULL Pro capacities are not a
  conflict), the subscription capacity snapshot taken from a quote, and a
  feature-key guard that always drops AI Tutor and AI Debugger. The pricing
  module stays the only commercial calculation; no second entitlement engine.
- `database/migrations/049_b2b_plan_catalogue_alignment.sqlite.sql` and
  `049_b2b_plan_catalogue_alignment.mysql.sql` — data-only, idempotent UPDATE
  that replaces only the untouched Free `storage_bytes=0` placeholder with
  200 MB; an administrator's later edit is preserved on rerun. No table, column
  or index changes; migration 048 is unchanged.
- `tools/tests/tests-b2b-entitlements.php` — pure suite for the plan defaults,
  subscription snapshots, mismatch detection, excluded-feature guard and
  validation boundaries.

Changed:

- `src/app.php` — loads `src/b2b_entitlements.php` after `src/b2b_pricing.php`.
- `tools/tests/run.sh` — registers the `b2b-entitlements` suite.
- `tools/tests/tests-b2b-backend.php` — asserts the Free 200 MB alignment and
  that both catalogue rows match the pricing plan.
- `tools/test_b2b_foundation.py` — focused check for migration 049 (scoped,
  idempotent, preserves later edits, MySQL mirror matches SQLite).

Tests actually run (on a throwaway copy of the deployed tree on the server,
PHP 8.2.35):

- `php -l` for `src/b2b_entitlements.php`, `src/b2b_pricing.php`, `src/app.php`,
  `tools/tests/tests-b2b-entitlements.php`, `tools/tests/tests-b2b-backend.php`:
  no syntax errors.
- `tools/tests/run.sh b2b-pricing b2b-entitlements b2b-backend`: suites passed
  3, failed 0 (`tests-b2b-entitlements.php`: 26 passed, 0 failed).
- `python3 -m unittest tools.test_b2b_foundation`: 17 tests OK.

Not included (deferred to later tasks): persisting quotes, orders, payments,
ZarinPal, subscription activation/renewal, checkout, public pricing UI,
calculator UI and employee management.

Deployment: not deployed to production and not merged into `main`. Migration
049 is not wired into `database/connection.php` and was not applied to any
database. Committed to `dev` only.

## 2026-12-29 — Task 03-C — Public B2B pricing page

Added:

- `src/b2b_pricing_views.php` — `page_b2b_pricing()` for the public
  `/business/pricing` page. Six labelled sections: hero, plan cards, plan
  capacity, billing periods, excluded features and the contact CTA. Every
  price, capacity, storage option and discount is printed from
  `b2b_pricing_quote()`, `b2b_pricing_plans()`,
  `b2b_pricing_storage_packages()`, `b2b_pricing_billing_periods()` and
  `b2b_pricing_excluded_features()`; no commercial value is repeated in the
  view. AI Tutor and AI Debugger stay excluded. The page has no calculator,
  capacity selector, checkout, cart, payment or activation; the only
  conversion path is `/contact`.
- `tools/tests/tests-b2b-pricing-page.php` — acceptance suite for the page:
  route, indexability, asset line, quote parity for every printed number,
  excluded features, link allowlist, RTL markup and Design System reuse.

Changed:

- `src/router.php` — routes `/business/pricing` to `page_b2b_pricing()`.
- `src/views.php` — the pricing page loads `landing.css` and `business.css`
  only (versioned by file mtime); `typography.css` and `style.css` stay global.
- `src/seo.php` — `/business/pricing` is indexable and in the sitemap.
- `src/breadcrumbs.php` — trail: خانه / Noventix Business / قیمت‌گذاری سازمانی.
- `src/app.php` — loads `src/b2b_pricing_views.php`.
- `src/business_views.php` — the «دیدن پلن‌ها و قیمت‌ها» CTA now points to
  `/business/pricing` instead of `/courses#plans`.
- `public/assets/business.css` — page-local `.bz-price-*` block appended;
  built from existing tokens and `.lp-*`/`.bz-*` components. No new `:root`,
  no new colour palette, no `!important`, no global style override.
- `tools/tests/run.sh` — registers the `b2b-pricing-page` suite.
- `tools/tests/tests-business-page.php` — link allowlist updated for the new
  pricing CTA.

Design System: reused `landing.css` primitives (`.lp__section`,
`--tinted`/`--dark`, `.lp__container`, `.lp__head`, `.lp__btn`, `.lp__title`,
`.lp__lede`, `.lp-plan*`, `.pill`), `business.css` components (`.bz-hero*`,
`.bz-frame*`, `.bz-final*`, `.bz-plans__table`) and the global tokens from
`style.css`/`typography.css`. No existing Design System file was modified
beyond the page-local block in `business.css`; no UI library was added.

Tests (PHP 8.2.35, fresh schema): `b2b-pricing-page` 105 passed, 0 failed;
`business-page` 126 passed, 0 failed; `b2b-pricing` 99 passed, 0 failed;
`b2b-entitlements` 26 passed, 0 failed. No browser or visual check was run.

Deployment: not deployed to production and not merged into `main`. No
migration, API, or dependency was added. Committed to `dev` only.

## 2026-12-29 — Task 04 — Interactive organization pricing calculator

Added:

- `src/b2b_pricing_api.php` — the read-only `GET /api/pricing/quote` endpoint.
  It parses `employees`, `managers`, `storage_gb` and `billing_period` from
  the query string, delegates validation to `b2b_pricing_validate_selection()`
  and pricing to `b2b_pricing_quote('pro', …)`. Answers `200 {ok:true,quote}`
  or `422 {ok:false,error:{code:'invalid_selection',fields}}`; an unexpected
  failure answers `500 {ok:false,error:{code:'calculation_failed'}}` without a
  quote. Response is `application/json; charset=utf-8`, `Cache-Control:
  no-store`, `X-Content-Type-Options: nosniff`. It carries no price, capacity
  or discount rule of its own and copies the engine payload (dropping internal
  byte/rial values).
- `public/assets/business-pricing.js` — the calculator script. Collects the
  form into a query string, debounces input (140 ms), aborts stale requests
  (`AbortController` + sequence guard) and renders the engine breakdown and
  totals with `textContent` using Persian digits. On `422` it maps
  `error.fields` to per-field messages (`aria-invalid`) and the shared alert;
  on any failure it replaces the amount with `—` and marks it unconfirmed.
  No price constant, discount factor or engine error code is hard-coded; the
  form is never submitted natively.
- `tools/tests/tests-b2b-pricing-calculator.php` — acceptance suite: endpoint
  payload parity with `b2b_pricing_quote()` for valid selections, 16 invalid
  selections → `422` field codes, spot values (7 employees / 2 managers /
  2 GB / annual → payable 90,709,200; monthly equivalent 7,559,100), rendered
  form markup, script safety and CSS/Design System checks.

Changed:

- `src/b2b_pricing_views.php` — `page_b2b_pricing()` gains the `#calculator`
  section: employee/manager number inputs bounded by the plan catalogue,
  storage-package and billing-period radios, server-rendered initial breakdown
  from `b2b_pricing_quote('pro', defaults)`, error slots, `role="alert"` and
  `aria-live="polite"` regions. No checkout, payment, order or activation.
- `src/router.php` — `GET /api/pricing/quote` routes to
  `b2b_pricing_quote_endpoint()` before the protected B2B API.
- `src/app.php` — loads `src/b2b_pricing_api.php`.
- `src/views.php` — `/business/pricing` also loads `business-pricing.js`
  (versioned by file mtime).
- `public/assets/business.css` — page-local `.bz-calc__*` block appended using
  existing tokens/components (no new `:root`, custom property, font or
  `!important`), with tablet (≤960px) and phone (≤560px) breakpoints.
- `tools/tests/tests-b2b-pricing-page.php` — now expects seven sections
  including `calculator` and the pricing asset line/route/api wiring.
- `tools/tests/run.sh` — registers the `b2b-pricing-calculator` suite.

Pricing engine connection: the browser calls `GET /api/pricing/quote`; the
endpoint calls the existing `b2b_pricing_validate_selection()` and
`b2b_pricing_quote('pro', $selection)` in `src/b2b_pricing.php`. The engine
was not modified. The initial figures are rendered server-side from the same
engine call; the client only displays the server answer.

Design System: reused `.lp-*`/`.bz-*` primitives and existing tokens
(`--brand`, `--err`, etc.). Full RTL markup with labelled fieldsets,
`aria-describedby`, error slots and live region; grid stacks at ≤960px and
options become single-column at ≤560px. No browser or visual check was run.

Tests (PHP 8.2.35, fresh schema): `b2b-pricing` 99 passed, 0 failed;
`b2b-pricing-page` 125 passed, 0 failed; `b2b-pricing-calculator` 138 passed,
0 failed; `business-page` 126 passed, 0 failed. `node --check` on the
calculator script passed.

Deployment: not deployed to production and not merged into `main`. No
migration, library or infrastructure was added. Committed to `dev` only.

## 2026-12-30 — Task 05-A — B2B organization order creation

Adds the creation of a pending organization order from the selection made in
the pricing calculator. Payment (Zarinpal request/callback/verify),
subscription activation, entitlements, UI and B2C payment were not touched.

- `src/b2b_orders.php` (new) — per-domain order service:
  - `b2b_order_create($context, $input)` requires `billing.manage` and a
    writable organization, then validates the selection (plan, employees,
    managers, storage package, billing period) through
    `b2b_pricing_validate_selection()` and re-prices it with
    `b2b_pricing_quote()`. Every stored money column comes from that quote.
  - Client-sent amounts (`amount_toman`, `payable_toman`, `amount_rial`,
    `payable_rial`) are only compared to the quote; any different figure is
    refused with 422 `amount_mismatch` and never stored.
  - A zero-priced plan (free) is refused with 422 `plan_not_purchasable`
    because `organization_orders` requires a positive amount.
  - Writes the order in one transaction together with its `order.created`
    audit event (a failing audit write rolls the order back). An
    idempotent replay of the same `(organization_id, request_key)` with the
    same selection returns the existing order (`created => false`); the same
    key with a different selection is 409 `request_key_conflict`.
  - Stores the price/capacity snapshot in the order row: `billing_period`,
    `billing_months`, `base_amount_toman`, `extra_capacity_toman` (extra
    employees + extra managers), `storage_toman`, `discount_toman`, plus the
    existing capacity and `amount_*` columns. Initial status is `pending`.
- `src/b2b_api.php` — loads `src/b2b_orders.php`; adds
  `POST /api/b2b/organizations/{id}/orders` (201 for a new order, 200 for a
  replayed request key).
- `database/migrations/050_organization_order_snapshot.sqlite.sql` and
  `…mysql.sql` (new) — add the six snapshot columns to `organization_orders`
  so an order keeps the price breakdown it was created with.
- `tools/tests/tests-b2b-backend.php` — new "orders" section: valid order,
  invalid input, server-side amount, tampered amount, unauthorized access
  (admin without `billing.manage` and API), tenant isolation, stored
  snapshot, duplicate/replayed request key and conflict, and rollback when
  the transaction fails.

Tests (PHP 8.2.35, fresh schema, SQLite): `b2b-backend` 925 assertions
passed, 0 failed (includes the new order tests).

Deployment notes: migration 050 is not wired into `database/connection.php`
and must be applied by the migration runner before the order endpoint is used
on an existing database. Not deployed to production and not merged into
`main`. Committed to `dev` only.
