# Nora AI — AI Customer Support employee for the Command Center

Hira (`hira-csr-agent`) = the **human** CSR. Nora AI (`nora-ai-csr`) = the **AI** Customer Support employee. Separate records, separate workflows.
Nothing here touches the Master workflow, the WhatsApp triggers, channel 44, `whatsapp-ai` or Hira.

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
Flow: Task Webhook (POST `awan-ai-tasks-nora`, Header Auth `X-Awan-Signature`) → Validate Event → Event Valid? → Deduplicate Event ID → Duplicate? → Respond 200 → Is Task Created? → Report Running → Validate Nora Agent and Department → Approval Check → Nora AI → Prepare Result → Has Output? → Report Completed; every failure → Failure Reason → Report Failed.
Before activating you must do (the file cannot contain them):
1. Create/choose the **Header Auth** credential: name `X-Awan-Signature`, value = the existing `N8N_WEBHOOK_SECRET` (same value as in the Inbox `.env`). Select it on the Webhook and the three HTTP nodes.
2. Paste the **approved CSR system prompt** into the `Nora AI` node (copied from the Master's CSR node; remove anything about sending to customers) and select the **same model credential/model** as the Master. I did not have n8n access, so these two are placeholders.
3. Check `ALLOWED_REPORT_HOST` in the Validate Event node (`inbox.maliksolution.com`). The secret is only ever sent to that host, to `task.report.url`.
Behaviour: report `running` → (HTTP 409, e.g. approval pending or task cancelled → stop quietly) → Nora answers as TEXT only → `completed` with `output`, `execution_id={{$execution.id}}`, `workflow_id={{$workflow.id}}` (retried 3×). Any error → `failed` with a short sanitized reason. Retries of the same event are answered 200 `duplicate` and not run twice (static data keyed on `X-Awan-Event-Id`, 7 days; works in the ACTIVE workflow, not in manual test runs).
Known limits (honest): an `ai.task.decision` event is only acknowledged — the decision event carries no instruction, so a task that Nora paused for approval is not resumed automatically (Nora's output is text for review, so phase 1 does not need approvals). The app stores the latest `completed` callback, so completion must be sent once (guaranteed by the de-duplication above).

## 3. Environment variables (Inbox `.env`, owner only)
`N8N_AI_TASKS_WEBHOOK_URL=https://<your-n8n-host>/webhook/awan-ai-tasks-nora` — https, no credentials, not equal to `N8N_WEBHOOK_URL`, path not `awan-inbox-csr-events`. `N8N_WEBHOOK_SECRET` already exists (16+ chars). Nothing else.
**Do NOT set it before reviewing the queue.** Every task with status Queued is sent on the next cron run (every minute) once the URL exists:
`SELECT dispatch_status, COUNT(*) FROM ai_task_requests WHERE status='queued' GROUP BY dispatch_status;` — cancel what you don't want in the Command Center first.

## 4. Safe go-live order
1. Backups exist (DB export + the n8n backup zip). 2. Apply section 1. Check AI Employees shows Nora AI (active, Customer Support). 3. Import the workflow, finish its 3 settings, test the Nora node with pinned data inside n8n (the report nodes would write to production, so leave them disconnected/unexecuted in that test). 4. Review/cancel queued tasks. 5. Activate the workflow (the Webhook only; no WhatsApp trigger is in it). 6. Set `N8N_AI_TASKS_WEBHOOK_URL`. 7. Send ONE task: Send to **Nora AI**, text "Reply with the single word NORA_TEST_OK" → Queued → Running → Completed with result + n8n execution id. Do not use customer data.

## 5. Rollback
1. Remove the `N8N_AI_TASKS_WEBHOOK_URL` line (tasks stay Queued again, nothing is sent). 2. Deactivate the n8n workflow. 3. `UPDATE ai_agents SET status='paused' WHERE slug='nora-ai-csr';` (or run the rollback SQL if it has no tasks). Master, Hira, `whatsapp-ai`, channel 44 and the Meta webhook are untouched throughout.

## 6. Local verification (throw-away DB, mock n8n; no real n8n/WhatsApp)
`php tests/ai_task_commands.php` — group "Nora AI": 12 checks; `tests/migration_check.php` covers 036 apply + rollback.
