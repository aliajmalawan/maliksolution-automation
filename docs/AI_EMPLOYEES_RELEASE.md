# AI Employees — deployment and rollback (for the owner to run; nothing here has been run on production)

Release branch `feature/release-ai-support` (consolidated: AI Employees `a2124d5` + Customer Support `56dd739`, merge `f8a9810`, test/guard updates `d351583`; base `8506d95`; pushed to GitHub, **not merged into `main`**). Migrations **027–035** belong to this release. **Nothing in this document was executed against production or staging**; production was never contacted. The complete plan (pre-checks, backups, staging-first sequence, rollback risks) is in `docs/PRODUCTION_RELEASE_PLAN.md`; read it first.

## 0. Scope and conflicts with other branches

| With | What collides | Consequence |
|---|---|---|
| `feature/desktop-api` (migrations 022–026) | It also builds a Command Center: same routes (`POST /ai-employees/command`, `GET /ai-employees/commands`, `GET /ai-employees/command`, `/command/cancel`), its own `AiCommandWebController`, changes in `AiAgentService` / `AiAgentController`, and it **alters a table called `ai_task_commands`** (023, 024, 026) | **Not part of this release** (separate Desktop AI Automation project, not merged). The two cannot both be merged as they are: the routes and the service/controller edits conflict. This release's tables are named `ai_task_requests` / `ai_task_approvals`, so the *databases* do not clash, but the *code* does. |
| `feature/ai-command-center` (migration 021 `ai_commands`) | Different table names; overlapping idea; 6 files conflict with this release (`AiAgentService.php`, `docs/AI_EMPLOYEES.md`, `command-center.js`, `_command_center.php`, `routes/web.php`, `tests/acceptance.php`) | **Not part of this release**; superseded by this release's Command Center. |
| Databases that ran the old `021_ai_task_commands` (commit 49f9ba0, removed in 8506d95) | A legacy table `ai_task_commands` (8 columns) may exist in production — **not verified**, production was not contacted | This release deliberately does not use that name (a `CREATE TABLE IF NOT EXISTS` would have kept the old shape). The legacy table and its rows are left untouched and are **not imported**; if you want the old "Draft" rows, they need a one-off import (not written). |

Migration numbers in this release: **027–035** (021 and 022–026 are used by other branches and are not included).

## 1. What the migrations cover

| # | Feature | Notes |
|---|---|---|
| 027 | Command Center submissions (`ai_task_requests`) | never touches the legacy `ai_task_commands` |
| 028 | Four-eyes approvals (`ai_task_approvals`) | needs 027 |
| 029 | Departments Technical Support and General Administration | `INSERT IGNORE` |
| 030, 032 | CSR Agent knowledge base, topics | |
| 031 | Rules Assistant (`automation_rules` columns, `match_type` ENUM gains `word`, `rules_log`) | **ENUM pre-check required** |
| 033 | Human handover history | |
| 034 | Agent health reports (used by Hira once its workflow exists) | |
| 035 | `rules_ai` channel mode (`whatsapp_channels.automation_mode` ENUM gains `rules_ai`) | **ENUM pre-check required** |

Customer Support (support dashboard, assignment, workload, claim) needs no migration.

## 2. Before deploying

1. The branch is committed and pushed; merging it into `main` is a separate decision of the owner and has not been done.
2. **Pre-checks on production (read-only), see `docs/PRODUCTION_RELEASE_PLAN.md` section 4.** In particular:
   * 031: `automation_rules.match_type` must be exactly `enum('contains','exact','starts_with')` (or already contain `'word'`);
   * 035: `whatsapp_channels.automation_mode` must be exactly `enum('off','ai','rules')` (or already contain `'rules_ai'`);
   * write down every channel's current mode: it must be unchanged after the release.
   If either ENUM differs, do not run the migration; re-plan.
3. **Verified backup** (database dump, application code, `storage/`, uploads, `.env` kept outside the web root; keep the `APP_KEY`): `gzip -t`, `tar tzf`, and a restore into a scratch database. Do not deploy without it.
4. **Staging first:** a copy of production data (or empty), same PHP 8.2 and extensions, own `.env`, mock Meta/n8n or a dedicated test WhatsApp number, never the production webhook.
5. Two administrator accounts exist (four-eyes rule: one submits, the other approves).

## 3. Deploy steps (staging, then production only after the browser checklist is done)

1. Staging: deploy the release commit, then `php database/migrate.php` — applies **027–035** in order; all are additive and idempotent except that 031 and 035 widen an ENUM (see the pre-checks). No existing row is changed.
2. Run the browser checklist `docs/AI_EMPLOYEES_BROWSER_CHECKLIST.md` and the staging checks of the plan (login and permissions, AI Employees, Rules Assistant, channel assignment, task submission and history, approval workflow, database integrity).
3. Production, in a low-traffic window: apply the migrations **before or immediately with** the code switch (the new code expects the new tables; the previous code ignores them). Preserve `.env`, `storage/`, uploads and all WhatsApp channel configuration. Do not change any channel's `ai`, `rules` or `off` mode and do not switch any number to `rules_ai`.
4. `.env`: `N8N_AI_TASKS_WEBHOOK_URL` is **optional and only for later**: leave it empty until the AI Task Orchestrator workflow exists (https, its production URL, **not** the Master URL; it uses the existing `N8N_WEBHOOK_SECRET`). Never paste values into chat or tickets.
5. Cron: `php cron/process_webhooks.php` every minute (already scheduled for the inbox; it now also sends/retries Command Center tasks and approval notices) and the hourly `cron/maintenance.php`.
6. Hire/enable AI employees for Technical Support and General Administration if you want tasks routed there (none were created).
7. Live verification (a real task through n8n, `rules_ai` → CSR, Hira) only after the corresponding workflows exist, on a dedicated test number: see section 6.

## 4. After deploying — what to look at

* AI Employees page: every agent card renders (Customer Support agents included), indicator turns **Live** within 15 s.
* System → Health: cron last run < 15 min; n8n connection card.
* Rules Assistant edit form: the "WhatsApp Channel Assignment" section lists the real numbers (masked), nothing pre-selected; Channels page: the mode selector offers "Rules → CSR Agent" only after 035.
* Channel modes and row counts equal the baseline recorded in the pre-checks.
* Logs → API logs: no `401` from `/api/n8n/agent-task`; PHP error log: no new errors.
* If the Command Center is used: a test task reaches Completed with a result and an execution ID, and a task needing approval cannot be approved by its submitter (needs the orchestrator, see section 6).

## 5. Rollback

Code: redeploy the previous release (the new code paths are additive; the new tables/columns are ignored by the previous release; without 027 the page shows "Setup needed" and the rest of the inbox is unaffected). Normally only the code is rolled back.

Database (only if you really must; export the affected tables first; run newest first, each file from `database/rollback/`):

1. `035_rules_ai_mode_down.sql` — numbers in `rules_ai` become `rules`.
2. `034_agent_health_reports_down.sql` — deletes stored health reports.
3. `033_handover_events_down.sql` — deletes the handover history.
4. `032_csr_knowledge_topics_down.sql` — removes the topic column (before 030).
5. `031_rules_assistant_down.sql` — deletes `rules_log`; `word` rules become `contains`; drops the eight added rule columns; assumes the original ENUM `contains/exact/starts_with`.
6. `030_csr_agent_down.sql` — deletes the CSR knowledge base and interaction log.
7. `029_ai_departments_support_admin_down.sql` — removes each new department unless an AI employee was placed in it.
8. `028_ai_task_approvals_down.sql` — **deletes the approval history**.
9. `027_ai_task_commands_down.sql` — **deletes every Command Center submission** (tasks already recorded in `ai_agent_tasks` are kept). Running 027 before 028 is refused by the database (foreign key); nothing is lost.

Back up first. Never restore an old database dump blindly over live data: dump the current database first and replay the conversations and messages received since the backup. The legacy `ai_task_commands` table is never touched by either direction. `tests/migration_check.php` exercises fresh install, upgrade from migration 020, upgrade with the legacy table present, and this rollback order on throw-away databases.

## 6. Verified locally versus pending live verification

**Verified locally** (automated suites on throw-away databases with test doubles of Meta and n8n, plus a local Chrome run): the 17 regression suites listed in `docs/PRODUCTION_RELEASE_PLAN.md`, migrations 027–035 and their rollbacks, the Command Center task flow and four-eyes approval, CSR/Rules/handover/health logic, channel assignment, the `rules_ai` routing with exactly-once claims, and the support inbox features.

**Pending live Meta/n8n verification (not claimed as working):**

* real WhatsApp inbound/outbound on the new code and the webhook subscription (unchanged by this release);
* `rules_ai` → CSR Agent through the real Master AI Automation workflow (tests only prove the event is queued once);
* human takeover and AI pause with the real workflows, and absence of duplicate replies from Hira/Master;
* the **AI Task Orchestrator** and **Hira CSR** workflows: **neither exists yet** (the orchestrator is specified in `docs/N8N_AI_TASK_ORCHESTRATOR.md`; no Hira workflow has been created). Without them Command Center tasks stay queued ("n8n not connected") and Hira cannot report health or answer customers.

The controlled test plan is `docs/RULES_AI_N8N_VERIFICATION.md` (dedicated test number, never real customer conversations).

## 7. Known limits

* Updates are polling (15 s), not push.
* A task stuck in *Running* because n8n never reports is not timed out by PHP; cancel it by hand.
* With one administrator account nobody can approve Command Center tasks (four-eyes).
* n8n side: specified, not built or tested (orchestrator); Hira workflow does not exist.
* Numbers in `rules` mode use the new Rules engine after the release (priority order, one reply per message, no reply while the AI is paused for a human takeover): review with the owner before deployment.
* Browser behaviour has been seen only on a local test database; the "Conversations per agent" table was not rendered there (no agent users) and is covered by the `support_dashboard` suite only.
