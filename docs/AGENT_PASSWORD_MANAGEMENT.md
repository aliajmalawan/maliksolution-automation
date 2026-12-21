# Agent password management (Agents & Teams → Passwords)

Status: implemented and tested on a throw-away database only. **Migration 038 has not been applied to any real database.**

## What it does
* **Passwords tab** (`/agents?tab=passwords`, permission `users.manage`): one row per account the signed-in admin may manage — account status, password last changed, first-login change (Pending / Completed), reset required (+ who and when), last sign-in. Flags and timestamps only: no hash, no password.
* **Reset password** (`POST /agents/reset-password`): Admin → Agents; Super Admin → every role. Never yourself and never the protected primary Super Admin.
  * a 16-character random password (CSPRNG, unambiguous alphabet, letters + digits) is generated on the server;
  * only `password_hash()` of it is stored; `must_change_password=1`, `password_reset_at`, `password_reset_by` are recorded; presence goes offline; failed-login lockout for that email is cleared;
  * the password is shown **once** on the response page (no redirect, no flash, no session, no JSON, no log, no audit text) with `Cache-Control: no-store`, `Pragma: no-cache`, `Referrer-Policy: no-referrer`; the page hides it after 60 s; reloading cannot show it again;
  * CSRF-protected POST, rate limited (10 resets / minute / administrator), audited as `password.reset` ("by user #N for email" — never the password).
* **Edit User**: the password field is gone for Agent accounts (UI) and a typed password for an Agent is rejected on the server. Managers/Admins keep the old behaviour (Super Admin only); it now also records who reset it. **Add User** keeps its initial temporary-password field.
* **Live status**: the tab polls `/agents/password-status` every 30 s through `App.realtime.watch` (the app's existing transport).
* **Dashboard**: a "Must change password" card (admins with `users.manage`) links to the tab.

## Sessions after a reset
`AuthMiddleware` compares `users.password_reset_at` with the session's `login_at`; a session created at or before the reset is ended ("Your password was reset by an administrator"). A new sign-in after the reset (with the temporary password) is a new session and is not affected. The user's own password change does not touch `password_reset_at`, so it does not end their session.
Clock note: both values are produced by the application server's clock/timezone (`date()` and `time()`), not the database clock.

## Migration 038 (`038_password_reset_tracking.php`)
Adds `users.password_reset_at DATETIME NULL`, `users.password_reset_by INT NULL` and FK `fk_users_pwreset_by → users(id) ON DELETE SET NULL`. Additive and idempotent; no row is updated, nothing is stored in plaintext.
Rollback: `database/rollback/038_password_reset_tracking_down.sql`.

Until 038 is applied the application keeps working exactly as before: the Passwords tab shows the status table with a notice, Reset is disabled and refused (nothing changes), `AuthMiddleware` falls back to the old query, Edit User keeps working for non-agent roles.

## Applying 038 to the LOCAL database (needs a separate approval)
Not to be run without that approval. Uses a dedicated runner (never `database/migrate.php`; the other pending migrations 013–016, 028–032, 034, 035 stay untouched).

1. Fresh backups (outside the repository), as in `docs/HUMAN_CSR_LOCAL_MIGRATION_RUNBOOK.md`:
   `powershell -File bin\local_db_backup.ps1 -Mode Logical` (the logical dump excludes the broken `audit_logs`) and, with MariaDB stopped or via the script, `-Mode Physical`.
   The runner refuses a dump that is older than 24 h, incomplete, tiny or inside the repo.
2. `C:\xampp\php\php.exe bin\local_pwreset_migrate.php` — CHECK (read-only); keep the printed fingerprints.
3. `C:\xampp\php\php.exe bin\local_pwreset_migrate.php --apply --confirm-db=awan_solutions --backup-file=<the new .sql dump>`
4. `C:\xampp\php\php.exe bin\local_pwreset_migrate.php --verify` — fingerprints (users, users 25/26/27 incl. password hashes, teams, roles, settings, AI agents, channels) must equal step 2.
5. Rollback if ever needed: run `database/rollback/038_password_reset_tracking_down.sql` against `awan_solutions` (removes the two columns and the migration record only), or restore the backup.

## Tests
`php tests/password_management.php` (throw-away DB only; refuses anything else). Scope guards for the protected files now accept exactly the approved edits (`password_change_is_approved()` in `tests/n8n_guard.php`: any other removed line in `AgentController.php` / `AuthMiddleware.php` fails) and exactly one new migration pair (038).
