# Production release plan — AI Employees + Customer Support

Production: https://inbox.maliksolution.com (cPanel, Core PHP + MySQL + WhatsApp Cloud API + n8n Cloud).
Status of this document: **plan written before any production change. Nothing here has been executed on production.**

## 1. What is in the release (branch `feature/ai-employees`)
AI Employees (departments, four-eyes approval, live state), AI Task Command Center (migrations 027–028), departments (029), CSR Agent + knowledge (030, 032), Rules Assistant incl. channel assignment (031), Handover (033), Agent health (034), `rules_ai` mode (035, plus the approved additive change to `N8nService.php`), tests and docs.
**Not in this branch:** `feature/support-inbox` (support dashboard/assignment; touches protected `ChatController.php`), `feature/ai-command-center` (migration 021 `ai_commands`; conflicts in 6 files), `feature/desktop-api` (never merged).

## 2. Migration audit (027 → 035)
Tracking: `database/migrate.php` records each file name in table `migrations` and skips recorded names. Files that no longer exist in the repository (the legacy `021_ai_task_commands.php`, removed in 8506d95) are simply ignored.

| # | Effect | Touches existing data/schema? | Risk |
|---|---|---|---|
| 027 | `CREATE TABLE IF NOT EXISTS ai_task_requests` | No. Deliberately NOT `ai_task_commands`: a legacy table with that name (8 columns) may exist in production and is never read, altered or dropped | low |
| 028 | `ai_task_approvals` (FK → `ai_task_requests`, needs 027) | No | low |
| 029 | `INSERT IGNORE` two departments | No row changed | low |
| 030 | `csr_knowledge`, `csr_interactions` (new) | No | low |
| 031 | ADD COLUMN ×6 on `automation_rules`, **`MODIFY match_type` ENUM adds `word`**, new `rules_log` | Existing rules keep their values. The ENUM redefinition must start from the production definition: pre-check below | **medium** |
| 032 | ADD COLUMN `topic` on `csr_knowledge` (guarded) | No | low |
| 033 | `handover_events` (new) | No | low |
| 034 | `ai_agent_health` (new) | No | low |
| 035 | **`MODIFY automation_mode` ENUM adds `rules_ai`** on `whatsapp_channels` | No row changes; brief table rebuild of a tiny table | **medium** |

Order is fixed by file name (027, 028 … 035); 028 requires 027. Rollbacks: `database/rollback/0NN_*_down.sql`, run newest first (035 → 027). 035 rollback turns `rules_ai` numbers into `rules`; 031 rollback keeps rules; 027/030/033/034 rollbacks delete the data of those features (back up first).

### Read-only pre-checks to run in phpMyAdmin (production) BEFORE migrating
```sql
SELECT name FROM migrations WHERE name >= '020' ORDER BY name;          -- what is already recorded
SHOW TABLES LIKE 'ai_task%';                                            -- ai_task_commands (legacy)? ai_task_requests/approvals already there?
SHOW COLUMNS FROM automation_rules LIKE 'match_type';                   -- must be enum('contains','exact','starts_with') (or already with 'word')
SHOW COLUMNS FROM whatsapp_channels LIKE 'automation_mode';             -- must be enum('off','ai','rules') (or already with 'rules_ai')
SELECT id, channel_name, automation_mode FROM whatsapp_channels;        -- note every mode; they must be identical after the release
SELECT COUNT(*) FROM automation_rules;  SELECT COUNT(*) FROM conversations;  SELECT COUNT(*) FROM messages;
```
Stop and re-plan if `match_type` or `automation_mode` has values other than the ones listed, or if any of the new tables already exists with a different shape.

### Execution plan
1. Maintenance-light window (low traffic). Backups verified (section 3).
2. Upload the release (section 4). Keep the existing `.env`, `storage/`, uploads.
3. cPanel Terminal: `cd <app root> && php database/migrate.php` — applies only pending files, prints `applied NNN_...`.
4. Re-run the pre-check queries; compare counts and channel modes (must be unchanged).
5. Smoke test (section 5). Stop and roll back on any failure.
No production number is switched to `rules_ai`, no Rules Assistant activation, no n8n workflow or webhook change.

## 3. Backups (required before any change; secrets stay out of every log)
- Database: cPanel → Backup (Full or MySQL) **or** `mysqldump --single-transaction --routines <db> | gzip > ~/backups/pre-release-YYYYMMDD.sql.gz` (credentials from the existing `.env`, never echoed).
- Code: `tar czf ~/backups/app-YYYYMMDD.tgz <app root>` excluding nothing (it includes `.env`: store the archive outside the web root, mode 600).
- `storage/` and uploads/media: included in the archive; also copy the media directory if it lives elsewhere.
- Verify: `gzip -t`, `tar tzf … | head`, file size > 0, and a restore test of the SQL into a scratch database.
Do not deploy without a confirmed, readable backup.

## 4. Deployment package
All files listed by `git diff --name-only 8506d95 <release commit>`. Never overwrite: `.env`, `storage/*`, uploads, `public/uploads`, any production-only config. Use the existing hosting mechanism (Git pull in cPanel or file upload) from the release commit only.

## 5. Post-deployment verification (record actual results)
Login/admin permissions · Dashboard · Live Inbox · AI Employees · the three Customer Support agents and profiles · Rules Assistant edit form (channel section shows real channels, nothing pre-selected) · Channels automation selector (existing modes unchanged; `Rules → CSR Agent` visible after 035) · Task Command Center / All Tasks / approvals · `php error log` empty of new errors · `cron/process_webhooks.php` run · a normal inbound test **only on a dedicated test number**.

## 6. Rollback
1. Stop activation changes (do not switch any number).
2. Application: restore the previous release from `app-YYYYMMDD.tgz` (keep `.env`, `storage`, uploads as they are now).
3. Database: the new tables are additive; the old code ignores them, so **normally no database restore is needed**. If a migration must be undone, use the matching `database/rollback/0NN_*_down.sql`, newest first, after exporting the affected table.
4. Restore `pre-release-*.sql.gz` only as a last resort and never over live data blindly: first dump the current database, then replay messages/conversations received since the backup.
5. Verify login, Live Inbox, inbound/outbound on the test number.

## 7. n8n / WhatsApp
Master AI Automation, Hira and the webhook subscriptions are not touched. The AI Task Orchestrator and `rules_ai` → CSR hand-off remain **unverified live** until the controlled test in `docs/RULES_AI_N8N_VERIFICATION.md` is run on a dedicated test number.
