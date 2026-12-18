# Production release plan — AI Employees + Customer Support

Production: https://inbox.maliksolution.com (existing cPanel hosting; Core PHP + MySQL + WhatsApp Cloud API + n8n Cloud).

**Status: plan only. Nothing in this document has been executed on production or on a staging server, and production was never contacted.** Statements below are split into *verified locally* (automated tests and a local browser run against throw-away databases and test doubles of Meta / n8n) and *not verified live* (needs real Meta, real n8n or the real production database).

## 1. The release branch

| Item | Value |
|---|---|
| Release branch | `feature/release-ai-support` (pushed to `aliajmalawan/maliksolution-automation`) |
| Base | `8506d95` (`main`; `main` is not changed by this release work) |
| `a2124d5` | AI Employees + Customer Support (Command Center, four-eyes approval, departments, CSR Agent, Rules Assistant, channel assignment, `rules_ai`, handover, agent health, tests, docs) |
| `56dd739` | Customer Support (support inbox: assignment, workload, claim, support dashboard), committed on `feature/support-inbox` |
| `f8a9810` | Merge of `feature/support-inbox` into the release branch (no conflicts) |
| `d351583` | Test and guard updates (base-relative protected-file guards) |
| Later commits | documentation-only commits (this file) |

**Not in the release:** `feature/ai-command-center` (migration 021 `ai_commands`; superseded by the Command Center of this release and in conflict with it in 6 files), `feature/desktop-api` (migrations 022–026, separate Desktop AI Automation project), Phase 8B Grant Management, and the Hira n8n workflow (it does not exist yet, see section 9).

Protected files relative to the base: `N8nService.php` carries only the approved additive `rules_ai` change (36 lines added, 6 replaced); `ChatController.php` carries only the audited Customer Support additions (eligibleAgents, claim, workload, assignment history, support assignment integration); no line about AI pause/resume was touched. `N8nController`, `ConversationService`, `WebhookService`, `WhatsAppService`, `AuthController`, `AgentController`, `Permissions`, `public/webhooks`, `public/index.php` and `app/Middleware` are identical to the base. The test guards in `tests/n8n_guard.php` compare against the base (merge-base with `main`), so they stay meaningful after commit.

## 2. What is verified and what is not

**Verified locally** (release branch, throw-away databases, mock Graph API, mock n8n):

* 17 automated suites pass: status 41, commands 172, csr 64, rules 67, handover 41, health 35, voice 39, live-state 12, migrations 32, acceptance 52 tests (743 checks), rules_activation 50, rules_ai 64, support_agents 67, support_dashboard 24, message_lifecycle 41, failure_handling 16, security_review 63.
* PHP lint (71 changed files) and JavaScript lint (8 files): no errors.
* Local browser run in real Chrome (26 of 27 checks): login, Rules Assistant edit form and channel assignment, CSR-fallback checkbox, Channels mode selector, save and reload, dashboard connection state, rule configuration and test panel, execution history, support dashboard, unassigned queue, workload API, claim (second claim refused), assignment history. The one check that did not pass looked for the "Conversations per agent" table, which was not rendered because the browser database had no agent users; that table was therefore not seen in a browser (the `support_dashboard` suite covers it).
* Migrations 027–035 apply on a fresh database, on an upgrade from 020, and with the legacy `ai_task_commands` table present; every rollback runs in reverse order (`tests/migration_check.php`).

**NOT verified live** (must not be described as working until tested):

* Real WhatsApp Cloud API traffic (inbound, outbound, 24-hour window, webhook subscription) on the new code.
* `rules_ai` → CSR Agent hand-off through the real n8n Master AI Automation workflow: only "the event is queued once in `n8n_outbox`" is proven.
* AI Task Orchestrator (the separate n8n workflow for Command Center tasks): **does not exist yet** (specified in `docs/N8N_AI_TASK_ORCHESTRATOR.md`).
* Hira CSR: **no n8n workflow exists**; only the inbox side (agent record, health-report action) is implemented and tested against a mock.
* The production database schema assumptions below, backups, staging and production behaviour.

## 3. Migration audit (027 → 035)

Tracking: `database/migrate.php` records each file name in the `migrations` table and skips recorded names. Files that no longer exist in the repository (the legacy `021_ai_task_commands.php`, removed in `8506d95`) are simply ignored. Run order is the file-name order.

| # | Effect | Existing data/schema touched? | Dependency | Risk |
|---|---|---|---|---|
| 027 | `CREATE TABLE IF NOT EXISTS ai_task_requests`. Deliberately **not** `ai_task_commands`: a legacy table with that name (8 columns) may exist in production and is never read, altered or dropped | No | none | low |
| 028 | `ai_task_approvals` (foreign key to `ai_task_requests`) | No | 027 | low |
| 029 | `INSERT IGNORE` of two departments (Technical Support, General Administration) | No row changed | `ai_departments` | low |
| 030 | `csr_knowledge`, `csr_interactions` | No | none | low |
| 031 | ADD COLUMN ×8 on `automation_rules` (name, rule_type, phrases, priority, hours_scope, cooldown_minutes, updated_by, updated_at; each guarded by a column check), **`MODIFY match_type` ENUM adds `word`**, new `rules_log` | Existing rules keep their values; the ENUM statement is not guarded | `automation_rules` | **medium** |
| 032 | ADD COLUMN `topic` on `csr_knowledge` (guarded) | No | 030 | low |
| 033 | `handover_events` | No | none | low |
| 034 | `ai_agent_health` | No | none | low |
| 035 | **`MODIFY whatsapp_channels.automation_mode` ENUM adds `rules_ai`** (guarded: skipped when already present) | No row changed | migration 012 column | **medium** |

Support (`feature/support-inbox`) needs no migration: it uses the existing `conversation_assignments` table (migration 007). The AI Employees tables from 017–020 are assumed present (`AiAgentService::MIGRATIONS` lists 017–020 and 027–035).

Both ENUM changes **append** a value at the end of the list, which MySQL/MariaDB normally applies without rebuilding the rows; both tables are small. This is expected behaviour, not checked on the production server version.

## 4. Mandatory production pre-checks (read-only)

Run in phpMyAdmin before anything else; all are `SELECT`/`SHOW`.

```sql
SELECT VERSION();
SELECT name FROM migrations WHERE name >= '020' ORDER BY name;      -- what is already recorded
SHOW TABLES LIKE 'ai_task%';             -- legacy ai_task_commands? ai_task_requests / ai_task_approvals already there?
SHOW TABLES LIKE 'csr%';  SHOW TABLES LIKE 'handover%';  SHOW TABLES LIKE 'rules_log';  SHOW TABLES LIKE 'ai_agent_health';
SHOW COLUMNS FROM automation_rules LIKE 'match_type';               -- ENUM pre-check for 031
SHOW COLUMNS FROM whatsapp_channels LIKE 'automation_mode';         -- ENUM pre-check for 035
SELECT id, channel_name, automation_mode, is_active, api_status FROM whatsapp_channels;   -- note EVERY mode: they must be identical afterwards
SELECT COUNT(*) FROM automation_rules;  SELECT COUNT(*) FROM conversations;  SELECT COUNT(*) FROM messages;
SELECT slug, status FROM ai_agents;
```

**ENUM pre-check requirements (stop and re-plan if they are not met):**

* **031:** `automation_rules.match_type` must be exactly `enum('contains','exact','starts_with')` (the original definition from `003_platform_modules.sql`), default `'contains'`, NOT NULL, or already contain `'word'`. Any other value list, collation or default means 031 would redefine the column from a wrong starting point: do not run it.
* **035:** `whatsapp_channels.automation_mode` must be exactly `enum('off','ai','rules')`, NOT NULL, default `'rules'`, or already contain `'rules_ai'`. Any other list: do not run it.
* No new table (027, 028, 030, 033, 034 and `rules_log`) may already exist with a different shape; a legacy `ai_task_commands` is fine (it is left untouched).
* The recorded channel modes are the baseline. After the release every channel must still show the same mode (no migration changes a row).

## 5. Requirements

* **PHP** 8.2 or newer with `curl`, `fileinfo`, `json`, `mbstring`, `openssl`, `pdo`, `pdo_mysql` (from `composer.json`). `zip` is optional (`MediaService` has a fallback).
* **Environment (`.env`, never printed or committed):** `APP_KEY` must stay exactly as it is (it decrypts the stored channel tokens and callbacks); `N8N_WEBHOOK_URL` and `N8N_WEBHOOK_SECRET` (needed for CSR routing); `N8N_AI_TASKS_WEBHOOK_URL` is **new and optional**: leave it empty until the AI Task Orchestrator exists (tasks then stay queued as "n8n not connected"); it must never be the Master webhook URL. Meta variables, `APP_URL`, `FORCE_HTTPS`, `TRUSTED_PROXIES`: unchanged.
* **Cron** (already scheduled for the inbox, check it): every minute `php cron/process_webhooks.php` (it now also sends and retries Command Center tasks and approval notices) and hourly `php cron/maintenance.php`.
* **Storage:** `storage/` writable by the PHP user; `storage/ai-commands` is created on first use; voice uploads are limited to 10 MB, so `upload_max_filesize` and `post_max_size` should be at least 10M.
* **Web root:** the project `.htaccess` blocks `tests`, `docs`, `database`, `storage` and other private folders.
* **People:** two administrator accounts (four-eyes approval: one submits, a different one approves).

## 6. Backups (required; secrets stay out of every log and report)

Do not deploy without a confirmed, readable, restorable backup.

1. **Database:** cPanel → Backup, or `mysqldump --single-transaction --routines <db> | gzip > ~/backups/pre-release-YYYYMMDD.sql.gz` (credentials from the existing `.env`, never echoed).
2. **Code:** `tar czf ~/backups/app-YYYYMMDD.tgz <app root>`. The archive contains `.env`: keep it outside the web root, mode 600.
3. **`storage/`, uploads and media:** included in the archive; copy the media directory too if it lives elsewhere.
4. **Verify every file:** `gzip -t`, `tar tzf … | head`, size greater than 0, and restore the SQL into a **scratch** database and compare row counts of `conversations`, `messages`, `whatsapp_channels`, `automation_rules`.
5. Keep the `APP_KEY` and the channel-mode list from section 4 with the backup.

## 7. Rollback and its risks

**Code first.** The new code paths are additive and the new tables/columns are ignored by the previous release, so normally only the code is rolled back and the database stays as it is. Restore the previous release (from the `tar` backup or the previous Git commit), keeping the current `.env`, `storage/` and uploads.

**Database rollback only if a migration itself must be undone**, newest first, from `database/rollback/`, after exporting every affected table:

| Order | File | What is lost or changed |
|---|---|---|
| 1 | `035_rules_ai_mode_down.sql` | numbers in `rules_ai` become `rules` (the CSR Agent stops answering unmatched messages there) |
| 2 | `034_agent_health_reports_down.sql` | stored health reports |
| 3 | `033_handover_events_down.sql` | handover history |
| 4 | `032_csr_knowledge_topics_down.sql` | the topic column (entries kept); must run before 030 |
| 5 | `031_rules_assistant_down.sql` | `rules_log`; rules with `word` become `contains` (matching changes); the eight added rule columns and their data; assumes the original ENUM `contains/exact/starts_with` |
| 6 | `030_csr_agent_down.sql` | CSR knowledge base and interaction log |
| 7 | `029_ai_departments_support_admin_down.sql` | the two departments, only if no AI employee is in them |
| 8 | `028_ai_task_approvals_down.sql` | approval history; must run before 027 |
| 9 | `027_ai_task_commands_down.sql` | every Command Center submission (`ai_agent_tasks` rows are kept) |

**Never restore an old database dump over live data blindly.** If a restore is unavoidable: first dump the current database, restore into a scratch database, then replay the conversations and messages received since the backup. Preserve incoming messages and newly received production data. After any rollback verify login, Live Inbox, and inbound and outbound on a test number.

## 8. Recommended deployment sequence (staging first)

1. **Pre-checks** (section 4) on production, read-only; compare with the expectations; send the results (secrets removed) for review.
2. **Backups** (section 6), verified, with a scratch-restore test.
3. **Staging** (own database restored from the production dump or an empty one, own `.env`, mock Meta/n8n or a dedicated test WhatsApp number, **never** the production webhook): deploy the release commit, apply migrations in order, then: application health check, login and permissions, AI Employees, Rules Assistant, channel assignment, task submission and history, approval workflow, database integrity. No message to a real customer.
4. **Production window** (low traffic): apply the migrations **before or immediately with** the code switch, because the new code expects the new tables and the old code ignores them. Upload the code from the release commit only; preserve `.env`, `storage/`, uploads and every WhatsApp channel configuration. Then `php database/migrate.php` (applies only pending 027–035).
5. **Post-checks:** re-run the section 4 queries (channel modes and row counts must equal the baseline), homepage and login, Dashboard, Live Inbox, AI Employees, the three Customer Support agents, Rules Assistant edit form, Channels mode selector, Task Command Center and All Tasks, approval workflow, PHP error log, a manual run of `cron/process_webhooks.php`, existing WhatsApp message processing (observed, not tested with customers).
6. **No production number is switched** to `rules_ai` or to the Rules Assistant, and no `ai`, `rules` or `off` mode is changed automatically. Activation only on a dedicated test number after the controlled test in `docs/RULES_AI_N8N_VERIFICATION.md`.
7. If anything critical fails: stop activation changes and follow section 7.

## 9. WhatsApp and n8n safety, and behaviour changes to expect

* Master AI Automation, Hira workflows and webhook subscriptions are not modified; no second webhook or trigger is created.
* **Numbers in `rules` mode behave differently after the release** (the new Rules engine replaces the old single-rule matching): rules are evaluated by priority, one reply per message, cooldowns, welcome and away messages are claimed per message before sending, a conversation with the AI paused (human takeover) is no longer answered by the rules, and a paused Rules Assistant agent sends nothing. Review this with the owner before deployment.
* Numbers in `ai` mode: unchanged queueing to n8n. `pauseAi` / `resumeAi` are untouched. `/api/n8n/action` escalate responses gain an additive `handover` key and a handover record (needs 033).
* `rules_ai` needs n8n configured and the AI auto-reply switch on; otherwise unmatched messages are logged as `csr_not_sent` and left for a human.
* **Not available yet:** the Hira CSR workflow and the AI Task Orchestrator workflow. Until they exist, Command Center tasks stay queued, and Hira cannot report health or answer customers.

## 10. Commands and SQL for the next phase

| Item | Kind |
|---|---|
| Section 4 queries; `php -v`; `php -m`; `php -i \| grep -E "upload_max\|post_max"`; `crontab -l` or the cPanel Cron Jobs page; `ls -la storage`; `git log` / `git status` on the server | **read-only** |
| `gzip -t`, `tar tzf`, restore into a scratch database | read-only for production |
| `mysqldump … \| gzip > …`, `tar czf …` | writes new backup files only |
| Code upload or `git pull` on the server | **modifies the application** |
| `php database/migrate.php` | **modifies the database** (027–035) |
| Adding `N8N_AI_TASKS_WEBHOOK_URL` to `.env` | **modifies configuration** (only when the orchestrator exists) |
| `php cron/process_webhooks.php` by hand | processes queued work |
| Rollback SQL (section 7) | **modifies the database**; export first |

## 11. Blockers

1. No production or staging access from the development side: pre-checks, backups, staging, deployment and migrations must be run by the owner (or with an access method the owner approves).
2. The real production schema is unknown until the section 4 results are available.
3. The deployment mechanism (git pull or manual upload) and whether a staging site exists are not confirmed.
4. No dedicated test WhatsApp number, so live Meta/n8n verification cannot start.
5. The Hira workflow and the AI Task Orchestrator workflow do not exist.
