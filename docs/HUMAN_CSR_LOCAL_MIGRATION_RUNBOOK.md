# Local runbook – Human Handover migrations 033 + 037 (LOCAL `awan_solutions` ONLY)

Status: PREPARED, NOT EXECUTED. Nothing in this file has been run against the local database. Do not use any of it on production.
Scope: exactly `033_handover_events.php` then `037_handover_phase1.php`. `database/migrate.php` must NOT be used (it would also apply 013–016, 028–032, 034, 035).

Files: `bin/local_handover_migrate.php` (runner), `bin/local_db_backup.ps1` (backups), `database/rollback/037_handover_phase1_down.sql` and `033_handover_events_down.sql`.
Backups are written to `C:\Users\<you>\backups\awan_solutions\<timestamp>\` (outside the repository). Dumps contain password hashes: keep them private, never commit them.

## 0. Read-only check first (changes nothing)
```
cd C:\xampp\htdocs\maliksolution
C:\xampp\php\php.exe bin\local_handover_migrate.php
```
Expected today: both migrations `recorded: no`, schema incomplete, "other pending migrations (NOT touched by this runner): 013…035", fingerprints printed. Save that output: it is the "before".

## 1. Logical backup (MariaDB running) – excludes the damaged `audit_logs`
```
powershell -ExecutionPolicy Bypass -File bin\local_db_backup.ps1 -Mode Logical
```
It prints the dump path, size, table count and SHA-256, and checks the file ends with "Dump completed". If `root` has a password, create a defaults file outside the repo (`[client]` with `user=` and `password=`) and add `-DefaultsFile <path>`; the password is never put on the command line or printed.
Manual equivalent:
```
C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --skip-lock-tables --routines --triggers --events --default-character-set=utf8mb4 --ignore-table=awan_solutions.audit_logs --result-file="C:\Users\<you>\backups\awan_solutions_manual.sql" awan_solutions
```
Restore test (optional, into a SEPARATE database, never over `awan_solutions`):
```
C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE DATABASE restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
C:\xampp\mysql\bin\mysql.exe -u root restore_check < "<dump>.sql"
C:\xampp\mysql\bin\mysql.exe -u root -e "DROP DATABASE restore_check"
```
(`audit_logs` is absent from the dump on purpose; the restore therefore has no `audit_logs` table.)

## 2. Physical copy (MariaDB STOPPED)
1. XAMPP Control Panel → MySQL → **Stop**. Wait until it shows stopped.
2. `powershell -ExecutionPolicy Bypass -File bin\local_db_backup.ps1 -Mode Physical`
   It refuses if `mysqld`/`mariadbd` runs or port 3306 listens; it copies the whole `C:\xampp\mysql\data` (including the damaged `audit_logs.ibd`, kept as evidence), compares file count and total bytes, and spot-checks `ibdata1`, `users.ibd`, `audit_logs.ibd` by SHA-256.
3. XAMPP Control Panel → MySQL → **Start**.
Physical restore (only if needed): stop MariaDB, rename `C:\xampp\mysql\data` to `data_broken`, copy the backup `data` folder back to `C:\xampp\mysql\data`, start MariaDB.

## 3. Apply (only after approval)
```
C:\xampp\php\php.exe bin\local_handover_migrate.php --apply --confirm-db=awan_solutions --backup-file="C:\Users\<you>\backups\awan_solutions\<timestamp>\awan_solutions_logical_<timestamp>.sql"
```
What it enforces: local host only, `--confirm-db` equal to the configured database, a backup file that exists, ends with "Dump completed", is under 24 h old and is outside the repository, one run at a time (advisory lock), fixed order 033 → 037, already-recorded migrations are skipped (schema re-verified), the migration is recorded only AFTER its schema is verified, the run stops at the first failure (037 never starts if 033 is not verified), and fingerprints of users, teams, team_members, role_permissions, agent_channels, settings, ai_agents and whatsapp_channels are compared before/after (exit code 2 if anything differs). It never writes to `audit_logs`, never creates the `migrations` table, never prints credentials.
Note: MariaDB commits `CREATE/ALTER TABLE` immediately, so DDL cannot be undone by a transaction. The migrations are additive and idempotent; if a step fails, the failing migration is not recorded and you use section 5.

## 4. Verification (read-only)
```
C:\xampp\php\php.exe bin\local_handover_migrate.php --verify
```
Plus these queries (mysql client, database `awan_solutions`; all read-only):
```sql
-- migration records
SELECT name, applied_at FROM migrations WHERE name IN ('033_handover_events.php','037_handover_phase1.php') ORDER BY name;      -- 2 rows
SELECT COUNT(*) FROM migrations;                                                                                                  -- was 19, now 21
-- tables, engine, indexes
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA='awan_solutions' AND TABLE_NAME LIKE 'handover%';      -- both InnoDB
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='awan_solutions' AND TABLE_NAME LIKE 'handover%' GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE;
-- 037 columns and defaults
SHOW COLUMNS FROM handover_events;                                   -- includes priority varchar(10) default 'normal', sla_due_at, acknowledged_at
SHOW CREATE TABLE handover_notifications;                            -- UNIQUE (handover_id,kind,channel,recipient_user_id), FK fk_hn_handover -> handover_events(id) ON DELETE CASCADE
-- nothing else changed
SELECT COUNT(*) FROM users;                                          -- 5
SELECT id, name, email FROM users WHERE id IN (25,26,27);            -- the three Human CSR accounts unchanged
SELECT t.id, t.name, COUNT(tm.user_id) FROM teams t LEFT JOIN team_members tm ON tm.team_id=t.id GROUP BY t.id;   -- team 5 with 3 members
SELECT COUNT(*) FROM agent_channels;                                 -- 0 (no number granted)
SELECT skey, svalue FROM settings WHERE skey LIKE 'handover%';       -- no rows: the preferred agent is NOT set by the migration
SELECT id, slug, name, status FROM ai_agents WHERE slug='hira-csr-agent';   -- unchanged
-- the other pending migrations are still pending
SELECT name FROM migrations WHERE name REGEXP '^(013|014|015|016|028|029|030|031|032|034|035)_';   -- 0 rows
```
Application check: sign in as an admin, open `/handover` → the screen loads without the "migration not applied" notice and shows the preferred-agent dropdown (do NOT save a choice until it is approved).

## 5. Rollback (reverse order: 037 first, then 033)
```
C:\xampp\mysql\bin\mysql.exe -u root awan_solutions < database\rollback\037_handover_phase1_down.sql
C:\xampp\mysql\bin\mysql.exe -u root awan_solutions < database\rollback\033_handover_events_down.sql
```
037 down: drops `handover_notifications`, the index and the three columns, deletes the three `handover_*` settings and the 037 record. 033 down: drops `handover_events` (the handover history) and deletes the 033 record. Neither touches users, teams, team_members, roles, permissions, conversations, messages or the AI pause state (verified on a throw-away copy). A half-applied step (a failure before its record was written) is cleaned the same way; The 037 file's `ALTER TABLE` needs the three columns to exist: if 037 stopped before adding them, run only the 033 file (and `DROP TABLE IF EXISTS handover_notifications`); the `DROP TABLE IF EXISTS` statements are safe when a table is absent. Full restore from backup is the last resort (sections 1–2).

## 6. Not part of this runbook
`audit_logs` repair, assigning any WhatsApp number (Channel 44 included), choosing Hira as the preferred agent, production, `.env`, Meta, n8n. Each needs its own approval.
