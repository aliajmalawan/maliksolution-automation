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

## 2. n8n workflow — `docs/n8n/nora_ai_task_orchestrator.json`
Name **Malik Solution - Nora AI Task Orchestrator** (separate workflow, imported inactive). Import: n8n → Workflows → Import from file. It does NOT contain the Master, a WhatsApp trigger/node, `/api/n8n/reply`, `/api/n8n/action`.
Flow: Task Webhook (POST `awan-ai-tasks-nora`, Header Auth `X-Awan-Signature`) → Validate Event → Event Valid? → Deduplicate Event ID → Duplicate? → Respond 200 → Is Task Created? → **Report Running → Approval Check (running result)** → Validate Nora Agent and Department → Nora AI → Prepare Result → Has Output? → **Report Completed**; AI errors, empty answers and a rejected result → Failure Reason → **Report Failed**.
Before activating you must do (the file cannot contain them):
1. Create/choose the **Header Auth** credential: name `X-Awan-Signature`, value = the existing `N8N_WEBHOOK_SECRET` (same value as in the Inbox `.env`). Select it on the Webhook and the three HTTP nodes.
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

## 3. Environment variables (Inbox `.env`, owner only)
`N8N_AI_TASKS_WEBHOOK_URL=https://<your-n8n-host>/webhook/awan-ai-tasks-nora` — https, no credentials, not equal to `N8N_WEBHOOK_URL`, path not `awan-inbox-csr-events`. `N8N_WEBHOOK_SECRET` already exists (16+ chars). Nothing else.
**Do NOT set it before reviewing the queue.** Every task with status Queued is sent on the next cron run (every minute) once the URL exists:
`SELECT dispatch_status, COUNT(*) FROM ai_task_requests WHERE status='queued' GROUP BY dispatch_status;` — cancel what you don't want in the Command Center first.

## 4. Safe go-live order
1. Backups exist (DB export + the n8n backup zip). 2. Apply section 1. Check AI Employees shows Nora AI (active, Customer Support). 3. Import the workflow, finish its 3 settings, test the Nora node with pinned data inside n8n (the report nodes would write to production, so leave them disconnected/unexecuted in that test). 4. Review/cancel queued tasks. 5. Activate the workflow (the Webhook only; no WhatsApp trigger is in it). 6. Set `N8N_AI_TASKS_WEBHOOK_URL`. 7. Send ONE task: Send to **Nora AI**, text "Reply with the single word NORA_TEST_OK" → Queued → Running → Completed with result + n8n execution id. Do not use customer data.

## 5. Rollback
1. Remove the `N8N_AI_TASKS_WEBHOOK_URL` line (tasks stay Queued again, nothing is sent). 2. Deactivate the n8n workflow. 3. `UPDATE ai_agents SET status='paused' WHERE slug='nora-ai-csr';` (or run the rollback SQL if it has no tasks). Master, Hira, `whatsapp-ai`, channel 44 and the Meta webhook are untouched throughout.

## 6. Local verification (throw-away DB, mock n8n; no real n8n/WhatsApp)
- `php tests/ai_task_commands.php` — group "Nora AI" (application side).
- `php tests/migration_check.php` — 036 creates Nora (active) and rolls back.
- `node tests/nora_workflow.js` — simulation of the workflow's retry, failure and duplicate handling (not an n8n run).
