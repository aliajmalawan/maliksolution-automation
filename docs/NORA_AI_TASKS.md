# Nora AI — AI Customer Support employee for the Command Center

Hira (`hira-csr-agent`) = the **human** CSR. Nora AI (`nora-ai-csr`) = the **AI** Customer Support employee. Separate records, separate workflows.
Nothing here touches the Master workflow, the WhatsApp triggers, channel 44, `whatsapp-ai` or Hira.

> **Newer design:** Nora as customer-facing CSR plus this task workflow inside one Master file is described in
> `NORA_AI_MASTER_INTEGRATION_PLAN.md` (built locally, not activated). There the task branch uses a Data Table for
> de-duplication and fewer retries, and it replaces importing the standalone file below. The AI Tasks URL can also be set
> in the Inbox (Integrations → n8n → Edit settings) instead of `.env`.

## 1. Application record (migration 036)
`database/migrations/036_nora_ai_agent.php` inserts ONE `ai_agents` row (INSERT IGNORE on the unique slug; only when the *Customer Support* department exists):
slug `nora-ai-csr` · name `Nora AI` · role `AI Customer Support Agent` · department `Customer Support` · platform `n8n` · source `NULL` · status `active` · model `NULL` (set it in AI Employees → Nora AI if you want it shown) · sort 101.
Rollback: `database/rollback/036_nora_ai_agent_down.sql` (removes the row only while it has no tasks; otherwise pause it).

### Apply on production (owner, cPanel → phpMyAdmin) — MODIFIES PRODUCTION (one row)
1. Backup first: phpMyAdmin → database → Export → Quick → SQL (keep the file).
2. READ ONLY checks (all must match): 
   `SELECT id,slug FROM ai_agents WHERE slug='nora-ai-csr';` → **0 rows**
   `SELECT name FROM ai_departments WHERE name='Customer Support';` → **1 row**
   `SELECT name FROM migrations WHERE name LIKE '03%' ORDER BY name;` → ends with `035_rules_ai_mode.php`
3. Run (same as the migration):
```sql
INSERT IGNORE INTO ai_agents (slug,name,role,department,description,responsibilities,icon,color,model,platform,status,sort,created_at)
SELECT 'nora-ai-csr','Nora AI','AI Customer Support Agent','Customer Support',
 'AI customer support employee. Takes Command Center tasks and returns a written result; it does not message customers from a task.',
 'Draft support answers and summaries from approved company knowledge.\nAnalyse support conversations and suggest next steps.\nPrepare replies for a human to review.',
 'fa-headset','#7C3AED',NULL,'n8n','active',101,NOW()
FROM ai_departments WHERE name='Customer Support' LIMIT 1;
INSERT IGNORE INTO migrations (name) VALUES ('036_nora_ai_agent.php');
```
   (If you prefer the repo method, deploy the code and run the single-migration script — never `migrate.php` blindly.)
4. READ ONLY verify: `SELECT id,slug,name,department,platform,source,status FROM ai_agents WHERE slug IN ('nora-ai-csr','hira-csr-agent','whatsapp-ai');` → Nora is new; the other two are unchanged. Share only this output.

### 1a. Identity transition: `nora-ai-csr` → `nora-ai-master` (migration 040; spec rev 6, C1 / D1-A / D1-R)
- **Same row, new identity.** 040 renames Nora's existing row (same id; tasks, external ids, events, approvals and credentials unchanged) to slug `nora-ai-master`, name `Nora AI Master`, role `Central AI Workforce Manager`, department `AI Operations` (added when missing). `status` is never assigned: a paused Nora stays paused. Hira and every other row are never written. The previous values are kept in `settings.nora_master_040_backup`.
- **Legacy alias.** `nora-ai-master` is canonical; `nora-ai-csr` stays an alias until a cleanup PR: after 040, `AiAgentService::findBySlug('nora-ai-csr')` returns the renamed row (Nora only, one direction; before 040 the new slug is not resolved). Both slugs are Nora for the credential rules (`NoraTaskAuth`: Nora secret required, shared secret refused), the isolation rules (no foreign parents, hand-offs or chats) and the callback HMAC gate (`AiTaskCallbackAuth::isNoraSlug()`). Both slugs are reserved: no other employee can get them. Responses echo the canonical slug.
- **Signatures (E6).** Nothing is normalised or re-signed: a callback is verified against the literal `agent` string of its body, so n8n must sign exactly what it sends (either slug). After 040 dispatched tasks carry `agent.slug = nora-ai-master` in the body and in the signed string; Nora's workflow must read the slug from the event instead of comparing it with a fixed `nora-ai-csr`. HMAC mode stays OFF.
- **Preconditions (all checked before and again under lock; any failure → rolled back, nothing written):** P1 the configured database; P2 036 recorded, 040 not; P3 `ai_agents`, `ai_departments`, `settings`, `migrations`, `ai_task_requests`, `ai_agent_tasks` are InnoDB; P4 exactly one `nora-ai-csr` and no `nora-ai-master`; P5 Nora paused; P6 no conflicting `AI Operations` department; P7 no backup row; P8 Nora idle (no in-flight command, task or decision notice); P9 Hira's checksum unchanged.
- **Local:** `php database/migrate.php` defers 040 (prints `defer`, writes nothing, does not record it) until Nora is paused and idle. It applies 040 only when `APP_ENV` is explicitly `testing`, `local`, `development` or `dev`.
- **Production safety (R1):** with any other `APP_ENV` — `production`, `prod`, `live`, anything else, or **not set** (production `.env` files carry no `APP_ENV`) — `migrate.php` always prints `defer   040_nora_ai_master.php` without touching the database, whatever Nora's status, and still runs every other migration. 040 can only be applied with `bin/prod_nora_master_040.php`.
- **Production (owner, separate approval; never `migrate.php`):** backup first, then
  1. `php bin/prod_nora_master_040.php --manifest=/path/outside/app/<deployed>.sha256` — dry-run: state, checks, plan token. The manifest lists the deployed bytes (SHA-256 or Git blob) of every agent-row-lock file (`AgentRowLockContract::FILES`) and of `AiTaskCallbackAuth.php`, `NoraMasterMigration.php`, `NoraMasterRefused.php` and the runner itself; generate it from the deployed commit.
  2. `php bin/prod_nora_master_040.php --apply --plan=<token> --manifest=<same file>` — locks (advisory lock, the cron worker's lock, row locks), repeats every check, compares the token, renames, post-check.
  3. Rollback: `php bin/prod_nora_master_040.php --rollback` (dry-run, state R-1…R-4) then `--rollback --plan=<token>`. Refused unless Nora is paused and idle, routing is `direct` and Hira is unchanged. Run it before redeploying older application files.

## 2. n8n workflow — `docs/n8n/nora_ai_task_orchestrator.json` (SUPERSEDED by §2b; kept for history and `tests/nora_workflow.js`)
Do not import this file any more: it has no task-HMAC check, uses the shared secret and only accepts `nora-ai-csr` with `routing.method='selected'`. Use §2b.
Name **Malik Solution - Nora AI Task Orchestrator** (separate workflow, imported inactive). Import: n8n → Workflows → Import from file. It does NOT contain the Master, a WhatsApp trigger/node, `/api/n8n/reply`, `/api/n8n/action`.
Flow: Task Webhook (POST `awan-ai-tasks-nora`, Header Auth `X-Awan-Delivery-Token`) → Validate Event → Event Valid? → Deduplicate Event ID → Duplicate? → Respond 200 → Is Task Created? → **Report Running → Approval Check (running result)** → Validate Nora Agent and Department → Nora AI → Prepare Result → Has Output? → **Report Completed**; AI errors, empty answers and a rejected result → Failure Reason → **Report Failed**.
Before activating you must do (the file cannot contain them):
1. Create **two new Header Auth** credentials, typed into n8n's credential store by the owner. *Nora delivery*: name `X-Awan-Delivery-Token`, value = `N8N_NORA_DELIVERY_TOKEN`; select it on the Webhook only. *Nora callbacks*: name `X-Awan-Signature`, value = `N8N_NORA_TASK_SECRET`; select it on every Report HTTP node. Do not use the shared `N8N_WEBHOOK_SECRET` credential in any Nora node (the JSON file and `scripts/build_nora_master.js` still name it: change the selection after import).
2. Paste the **approved CSR system prompt** into the `Nora AI` node (copied from the Master's CSR node; remove anything about sending to customers) and select the **same model credential/model** as the Master. I did not have n8n access, so these two are placeholders.
3. Check `ALLOWED_REPORT_HOST` in the Validate Event node (`inbox.maliksolution.com`). The secret is only ever sent to that host, to `task.report.url`; redirects are not followed.

### Callback handling (retries and failures)
Each of the three reports is: HTTP node (never throws on a status; a network error continues with no status) → Classify (Code) → Switch → Wait → same HTTP node. There is no node-level "Retry On Fail". The same body is sent again; Nora is never run again for a retry.

| Inbox answer | running (3 attempts; waits 5s, 15s) | completed (5 attempts; waits 5, 15, 30, 60s) |
|---|---|---|
| 2xx | Nora starts | done |
| timeout / no response, 408, 425, 429, 5xx | retry; then **Alert** (execution fails), Nora does not run | retry; then **Alert**; task is **not** marked failed |
| 409 `approval_pending` | stop quietly | **Alert** (the answer could not be recorded) |
| 409 `cancelled` | stop quietly | stop quietly |
| 422 | Alert | certainly not stored → report `failed` with the reason |
| 401, 404, other 4xx, 3xx, other 409 | **Alert**, no retry | **Alert**, no retry |

`failed` reports use the same rules as `completed` (422 is an Alert there). "Alert" = a *Stop and Error* node: the execution shows as failed in n8n with a readable message (task id, HTTP status, reason; no task text or secrets). Nora's answer stays in that execution's `Prepare Result` node. Set an n8n Error Workflow if you want to be notified.

**What an Alert leaves behind (needs a person):** a `running` alert leaves the task *Queued* in the Command Center; a `completed` alert leaves it *Running* (or Completed, if the Inbox stored it and only the answer was lost). Check the task; use Cancel / Retry there. Retry creates a new run with a new event id.

**Duplicates:** a repeated delivery of the same `X-Awan-Event-Id` is answered 200 `duplicate` and not run (static data, 7 days; ACTIVE workflow only, not manual test runs). n8n saves static data when an execution ends, so a second delivery arriving while the first is still running is **not** caught; the Inbox only redelivers when it did not receive the immediate 200.

**Not verified in n8n:** this behaviour is checked by `node tests/nora_workflow.js`, a simulation of the workflow file. Confirm the node options (status handling, Wait, static data) in your n8n version before relying on it.

Known limits: an `ai.task.decision` event is only acknowledged (it carries no instruction, so a paused task is not resumed). The app stores the latest `completed` callback. A task sent without an agent (orchestrator routing) is taken by the `running` report before the workflow sees it is not Nora's and reports it failed: always choose **Send to: Nora AI**, and do not use this webhook for other employees.

## 2b. S2 — n8n workflow "Nora AI Workforce Tasks" — `docs/n8n/nora_ai_workforce_tasks.json`
Owner decisions D-S2-1…3 (2026-12-25). Built by `node scripts/build_nora_workforce.js <STAGING_Nora_Task_Section_from_e98ab55a.json>` from the reviewed staging export (pinned SHA-256; `--check` compares the committed file with a fresh build). It is **not** built from, and never changes, the WhatsApp Master workflow; it shares no node, webhook, Data Table or credential with it or with Hira's workflow.

**Nora-first (D-S2-1).** Once migration 040 has run (exactly one row `nora-ai-master`), every NEW Command Center task is given to Nora AI Master, whatever was asked for. The request is still validated as before (an explicit choice of Hira, a paused / planned / built-in employee or a locked department is refused). What was asked for becomes a hint: `requested_agent_id` (explicit or manual choice) and the routing reason; the delivery carries `routing.requested_agent` / `routing.requested_department` (not signed, never used for authorization). While Nora cannot take work (paused, planned, locked department) new tasks wait in **Pending assignment** and manual assignment is refused: no other employee receives them. Before 040 nothing changes. Tasks routed before are not touched. Delegation to other AI employees is **not** part of S2 (spec PR #3: `delegate` / `verify`); Nora completes the task herself.

**Routing methods (D-S2-3).** Nora receives `selected` (an employee was chosen), `department` (department chosen or inferred, or nothing matched), `keyword` (a capability match or a tie between matches) or `manual` (Assign in Pending assignment). The workflow refuses every other method (`orchestrator`, `pending`, …) with 400.

**Path (D-S2-2).** `POST /webhook/awan-ai-tasks-nora-master`. The Inbox refuses (`unsafe`, tasks wait, nothing is sent) the retired path `awan-ai-tasks-nora` for both webhooks and refuses `awan-ai-tasks-nora-master` as `N8N_AI_TASKS_WEBHOOK_URL`.

**Identity.** Accepted pairs: `nora-ai-master` + `AI Operations` (after 040) and the legacy alias `nora-ai-csr` + `Customer Support` (before 040); a mixed pair, a case variant, Hira, any other employee or no employee → 400. Callbacks carry exactly the slug that was received (signed as sent); the Data Table stores slug and department per task, and recovery reports under the stored slug.

**Security (three separate credentials, created by the owner in n8n; values never in files, chat or exports):**

| n8n credential (name in the export) | Type | Used on | Value |
|---|---|---|---|
| `Nora Delivery Token` | Header Auth, name `X-Awan-Delivery-Token` | Task Webhook | `N8N_NORA_DELIVERY_TOKEN` |
| `Nora Callback Secret` | Header Auth, name `X-Awan-Signature` | Report Running / Completed / Failed, Check Task Status, Report Stuck Failed | `N8N_NORA_TASK_SECRET` |
| `Nora Task HMAC` | Crypto (HMAC-SHA256, hex) | Compute HMAC and the four Compute Callback HMAC nodes | `N8N_AI_TASKS_HMAC_KEY` |
| `Nora OpenAI` | model provider | Nora Chat Model | the owner's model key |

Never select `Header Auth account`, `Crypto account 2` or any other WhatsApp Master / Hira credential in this workflow. Inbound: wrong or missing token → 403; wrong HMAC, body changed after signing, timestamp older than 300 s → 400; no HMAC key → 503. Callbacks: `X-Awan-Signature` (Nora secret) + `X-Awan-Callback-Signature` (v1; recovery uses contract v2 with `X-Awan-Run-Event-Id`). `completed` is never sent without output and `execution_id` (the Inbox also refuses it with 422).

**Reliability.** Same event id twice → 200 duplicate, Nora runs once (Data Table `nora_ai_workforce_task_events`; create it with the columns of *Register Event*, then set its id in every Data Table node). Callback 5xx / no answer → 3 attempts (5 s, 15 s), then an alert without marking the task failed; 401/403 → alert naming the credential; 409 cancelled → stop. The Inbox retries deliveries 6× (1 min … 1 h); any other 4xx fails the task visibly.

**Data Table `nora_ai_workforce_task_events` (schema).** Create it new (do not reuse the staging table `nora_task_events_stage`: it lacks the last two columns) with exactly these 9 columns, **all of type String**:

| Column | Holds |
|---|---|
| `event_id` | delivery event id (the Inbox's `X-Awan-Event-Id`) |
| `execution_id` | n8n execution that registered the row |
| `external_id` | task UUID |
| `state` | `registered` → `accepted` → `waiting` (draft awaits approval) → `finished` |
| `registered_at` | epoch milliseconds **as text** (`String(Date.now())`); the workflow compares it with `Number()`, so it must stay String, not Number or Date |
| `instruction` | task text, kept only while a draft waits for approval, emptied when finished |
| `draft` | Nora's draft while it waits for approval, emptied when finished |
| `agent_slug` | `nora-ai-master` or the legacy `nora-ai-csr`; recovery only handles rows with one of these |
| `agent_department` | department received with the task (audit only) |

n8n adds `id`, `createdAt` and `updatedAt` itself; do not create them. **Do not create any unique constraint or index** (for example on `event_id`). Duplicate detection is done by the workflow: *Register Event* always inserts, *Read Event Rows* reads every row with that `event_id`, and *Deduplicate Event ID* lets the row with the **smallest system `id`** own the event (a row still `registered` after 45 s counts as a dead run). A unique constraint would make the second insert fail with an error instead of the clean `200 duplicate` answer. Finished rows stay in the table; delete old `finished` rows from time to time.

**Import and go-live (owner):** import the file (it is inactive and has no workflow id, so it cannot overwrite an existing workflow) → create the Data Table and the four credentials → select them → review the system prompt in *Nora AI* → run the staging test plan (E1–E18 of `S2_NORA_N8N_IDENTITY_AUDIT.md`) against a staging Inbox → activate → set `N8N_NORA_TASKS_WEBHOOK_URL` to `https://<n8n-host>/webhook/awan-ai-tasks-nora-master`. Migration 040 only afterwards, with the guarded runner (§1a).

## 3. Environment variables (Inbox `.env`, owner only)
| Variable | Value |
|---|---|
| `N8N_NORA_TASKS_WEBHOOK_URL` | `https://<your-n8n-host>/webhook/awan-ai-tasks-nora-master` (§2b) — https, no credentials, not the Master webhook, not the retired `awan-ai-tasks-nora`, not the same webhook as `N8N_AI_TASKS_WEBHOOK_URL` (all refused) |
| `N8N_NORA_TASK_SECRET` | a new secret, 32+ characters, different from `N8N_WEBHOOK_SECRET` and `N8N_AI_TASKS_HMAC_KEY`. Create it yourself; never commit it |
| `N8N_NORA_DELIVERY_TOKEN` | a new secret, 32+ characters, different from the three others. Header Auth value of Nora's webhook |
| `N8N_AI_TASKS_HMAC_KEY` | unchanged |

**Do not put Nora's URL in `N8N_AI_TASKS_WEBHOOK_URL`** (nor in Integrations → n8n → AI tasks): that one receives the tasks of every other AI employee.

**Credential rules** (`NoraTaskAuth`). The caller is identified by which secret it sends in `X-Awan-Signature`, not by the `agent` in the body:

| Secret sent | `/api/n8n/agent-task` for Nora | `/api/n8n/agent-task` for another agent | `/api/n8n/reply`, `/api/n8n/action` |
|---|---|---|---|
| `N8N_NORA_TASK_SECRET` | accepted (every action) | 403 `agent_not_allowed_for_credential` | 401 |
| `N8N_WEBHOOK_SECRET` | 401 `nora_auth_required` | unchanged | unchanged |

If `N8N_NORA_TASK_SECRET` is missing or unsafe, requests for Nora answer 503 `nora_auth_not_configured`; there is no fallback. The callback HMAC is a separate, later check and is unchanged. In n8n, the four Report nodes need a new Header Auth credential (header `X-Awan-Signature`, this value) instead of the shared one.

**What n8n sees and what it does not.** n8n keeps the headers and body of a received request in its execution data, so a delivery to Nora's webhook never carries a credential that opens the Inbox:

| Value | How n8n gets it | Sent by the Inbox? | What it opens |
|---|---|---|---|
| `N8N_NORA_TASK_SECRET` | typed into n8n's credential store | never | `/api/n8n/agent-task`, Nora only |
| `N8N_AI_TASKS_HMAC_KEY` | typed into n8n's credential store | never (only signatures made with it) | nothing by itself |
| `N8N_WEBHOOK_SECRET` | not needed by any Nora node | not to Nora's webhook | the shared endpoints |
| `N8N_NORA_DELIVERY_TOKEN` | typed into n8n's credential store | with every delivery (`X-Awan-Delivery-Token`) | Nora's n8n webhook only; the Inbox accepts it nowhere |

The token only lets a request in; the *Verify HMAC* node must still reject it unless the signature is valid. In n8n, use the credential selector, never an expression, Set/Code node or `$env` for these values (those would appear in execution data). If a callback quotes one of them (for example an n8n error text), the Inbox redacts it before storing; inside `external_id` or `kind` it is refused (422 `credential_in_payload`). The older per-employee approval webhook (`AI_N8N_CALLBACKS`) sends the shared secret and is therefore never called for Nora.

**Dispatch rules.** Nora's tasks and approval decisions are sent only while she is `active`; paused, they stay queued ("On hold") without using an attempt. Pausing does not recall a task n8n already accepted, but its callbacks are refused (409 `paused`). On the shared webhook Nora is not offered to the orchestrator, so she only gets tasks routed or assigned to her in the Inbox.

**Completed is final.** A callback (any agent) that would move a completed task to another status gets 409 `already_completed`; repeating `completed` is accepted.

**Do NOT set the webhook before reviewing the queue.** Every task with status Queued is sent on the next cron run (every minute) once the URL exists:
`SELECT dispatch_status, COUNT(*) FROM ai_task_requests WHERE status='queued' GROUP BY dispatch_status;` — cancel what you don't want in the Command Center first.

## 4. Safe go-live order
1. Backups exist (DB export + the n8n backup zip). 2. Apply section 1. Check AI Employees shows Nora AI (active, Customer Support). 3. Import the workflow, finish its 3 settings, test the Nora node with pinned data inside n8n (the report nodes would write to production, so leave them disconnected/unexecuted in that test). 4. Review/cancel queued tasks. 5. Activate the workflow (the Webhook only; no WhatsApp trigger is in it). 6. Set `N8N_NORA_TASK_SECRET` and `N8N_NORA_DELIVERY_TOKEN`, then `N8N_NORA_TASKS_WEBHOOK_URL`. 7. Send ONE task: Send to **Nora AI**, text "Reply with the single word NORA_TEST_OK" → Queued → Running → Completed with result + n8n execution id. Do not use customer data.

## 5. Rollback
1. Remove the `N8N_NORA_TASKS_WEBHOOK_URL` line (her tasks stay Queued again, nothing is sent). 2. Deactivate the n8n workflow. 3. `UPDATE ai_agents SET status='paused' WHERE slug IN ('nora-ai-master','nora-ai-csr');` — both slugs: after migration 040 the row is `nora-ai-master`, and the old `WHERE slug='nora-ai-csr'` would change nothing. Check with `SELECT id, slug, status FROM ai_agents WHERE slug IN ('nora-ai-master','nora-ai-csr');` (exactly one row, `paused`). With Nora-first active (after 040) new tasks then wait in Pending assignment; nothing is sent to anyone else. (Or run the rollback SQL if it has no tasks; to undo 040 itself use `bin/prod_nora_master_040.php --rollback`, §1a.) Master, Hira, `whatsapp-ai`, channel 44 and the Meta webhook are untouched throughout.

## 6. Local verification (throw-away DB, mock n8n; no real n8n/WhatsApp)
- `php tests/nora_workforce_e2e.php` — S2: Nora-first routing, webhook paths, delivery and the whole loop through the simulated "Nora AI Workforce Tasks" workflow against a local Inbox (applies 040 in its throw-away DB only).
- `node tests/nora_workforce_workflow.js [<staging export>]` — S2: static checks and n8n-side scenarios of `docs/n8n/nora_ai_workforce_tasks.json` (with the staging export: also compares it with a fresh build).
- `php tests/ai_task_commands.php` — group "Nora AI" (application side).
- `php tests/migration_check.php` — 036 creates Nora (active) and rolls back.
- `node tests/nora_workflow.js` — simulation of the workflow's retry, failure and duplicate handling (not an n8n run).
