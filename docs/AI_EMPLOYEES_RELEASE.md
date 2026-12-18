# AI Employees — deployment and rollback (for the owner to run; nothing here has been run on production)

Branch `feature/ai-employees` (uncommitted at the time of writing). **Nothing in this document was executed against production**; production was never contacted.

## 0. Read first: conflicts with other branches

| With | What collides | Consequence |
|---|---|---|
| `feature/desktop-api` (migrations 022–026) | It also builds a Command Center: same routes (`POST /ai-employees/command`, `GET /ai-employees/commands`, `GET /ai-employees/command`, `/command/cancel`), its own `AiCommandWebController`, changes in `AiAgentService` / `AiAgentController`, and it **alters a table called `ai_task_commands`** (023, 024, 026) | The two cannot both be merged as they are: the routes and the service/controller edits conflict. **Owner decision needed**: one Command Center pipeline. This branch's tables are named `ai_task_requests` / `ai_task_approvals`, so the *databases* do not clash, but the *code* does. Not modified here (separate project). |
| `feature/ai-command-center` (migration 021 `ai_commands`) | Different table names; overlapping idea | Same decision as above |
| Databases that ran the old `021_ai_task_commands` (commit 49f9ba0, removed in 8506d95) | A legacy table `ai_task_commands` (8 columns) may exist in production — **not verified**, production was not contacted | This branch deliberately does not use that name (a `CREATE TABLE IF NOT EXISTS` would have kept the old shape). The legacy table and its rows are left untouched and are **not imported**; if you want the old "Draft" rows, they need a one-off import (not written). |

Migration numbers 027, 028, 029 are free in every branch (highest elsewhere: 026).

## 1. Before deploying

1. Decide the conflicts above and get the branch committed/merged by your own process (this change was not committed).
2. Full backup: database dump + `storage/` + `.env`. Keep the `APP_KEY`.
3. Staging first: copy of production data (or empty), same PHP 8.2 and extensions.
4. Two administrator accounts exist (four-eyes rule: one submits, the other approves).

## 2. Deploy steps (staging, then production only after the browser checklist is done)

1. Put the code on the server (your normal deployment).
2. `php database/migrate.php` — applies **027** (`ai_task_requests`), **028** (`ai_task_approvals`), **029** (two departments). All three are idempotent and additive; no existing table or row is changed.
3. `.env`: add `N8N_AI_TASKS_WEBHOOK_URL` (https, the *AI Task Orchestrator* workflow's production URL; **not** the Master URL). Uses the existing `N8N_WEBHOOK_SECRET`. Never paste values into chat or tickets.
4. Cron: `php cron/process_webhooks.php` every minute (already scheduled for the inbox; it now also sends/retries Command Center tasks and approval notices).
5. Create the n8n workflow from `docs/N8N_AI_TASK_ORCHESTRATOR.md` (not done; needs n8n access).
6. Hire/enable AI employees for Technical Support and General Administration if you want tasks routed there (none were created).
7. Run `docs/AI_EMPLOYEES_BROWSER_CHECKLIST.md` end to end; then one real task (text, then voice) through the real n8n.

## 3. After deploying — what to look at

* AI Employees page: nine cards, indicator turns **Live** within 15 s.
* System → Health: cron last run < 15 min; n8n connection card.
* A test task reaches Completed with a result and an execution ID; a test task needing approval cannot be approved by its submitter.
* Logs → API logs: no `401` from `/api/n8n/agent-task`.

## 4. Rollback

Code: redeploy the previous release (the new code paths are additive; without 027 the page shows "Setup needed" and the rest of the inbox is unaffected).

Database (only if you really must; run in this order, each file from `database/rollback/`):

1. `029_ai_departments_support_admin_down.sql` — removes each new department unless an AI employee was placed in it.
2. `028_ai_task_approvals_down.sql` — **deletes the approval history**.
3. `027_ai_task_commands_down.sql` — **deletes every Command Center submission** (tasks already recorded in `ai_agent_tasks` are kept). Running 027 before 028 is refused by the database (foreign key); nothing is lost.

Back up first. The legacy `ai_task_commands` table is never touched by either direction. `tests/migration_check.php` exercises fresh install, upgrade from migration 020, upgrade with the legacy table present, and this rollback order on throw-away databases.

## 5. Known limits

* Updates are polling (15 s), not push.
* A task stuck in *Running* because n8n never reports is not timed out by PHP; cancel it by hand.
* With one administrator account nobody can approve Command Center tasks (four-eyes).
* n8n side: specified, not built or tested.
* Browser behaviour: not verified until the checklist is done.
