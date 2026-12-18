# Customer Support — the three AI employees: Phase 1 audit

Scope: CSR Agent, Rules Assistant, "Hira — CSR Agent". **Read-only audit of the code and of the local test data.** Production (database, `.env`, n8n, Meta) was not contacted, so everything that only exists there is marked **NOT VERIFIED**. Nothing was changed.

## Headline findings

1. **CSR Agent and Rules Assistant exist as AI-employee records in the code** (migrations 017/018, source `n8n_reply` and `rules`). They are real, working inbox features whose executions are recorded as tasks.
2. **Hira is not an AI employee in this repository.** No migration, seed or service creates an `ai_agents` row for Hira. In the isolated Hira module (`feature/hira-hybrid-csr`, uncommitted, feature flags off, mock notifier only) she is a **human user** in the `users` table (found through `HIRA_CSR_AGENT_EMAIL`) who receives difficult conversations. If your production page shows a "Hira — CSR Agent" card it was created by hand in the "Hire an AI employee" form; I cannot see it. **Decision for you: is Hira a human CSR (my reading) or an AI employee?**
3. The code seeds **12** agents (3 built-in from 017 + 7 planned from 018 + 2 planned social roles from 019). Your page shows **14**: two records exist only in production and are unknown to me (possibly Hira and one more).
4. **"Connected" for CSR Agent and Rules Assistant is currently derived from configuration, not from evidence of work** (`AiAgentService::ops()`, `CONFIG_BASED`). It does not look at their execution history even though that history exists. That conflicts with "never mark Connected without real evidence" and is the main thing to fix (Phase 2).
5. The Claude model is **not** called from PHP (no Anthropic/Claude API code in the repository). `model = "Claude"` is a label; the real model, prompt and routing live inside the Master AI Automation workflow in n8n, whose export is not in the repository.

## Per agent

| Item | CSR Agent | Rules Assistant | Hira — CSR Agent |
|---|---|---|---|
| Record | `ai_agents` slug `whatsapp-ai`, renamed by 018 | slug `rules-assistant` | **No record in code.** Human user + `hira_csr_*` test tables (not in the production migration runner) |
| ID | assigned at install (not known without production) | same | unknown |
| Department / role | Customer Support / Customer service representative | Customer Support / Greetings, keywords & away messages | n/a in code |
| Model / provider | label "Claude", platform n8n; actual model inside n8n (**not inspectable**) | "Rule-based (no AI model)", built-in | n/a (human) |
| Integration | `N8N_WEBHOOK_URL` + `N8N_WEBHOOK_SECRET` (Master AI Automation). Out: `n8n_outbox` event `message.received`. In: `POST /api/n8n/reply`, `/api/n8n/*` (header `X-Awan-Signature`) | `AutomationService` (Automation Settings: greeting, keywords, away message) | Isolated: `POST /api/hira/handover` (off), `X-Hira-Signature`, mock WhatsApp notifier only |
| Webhook / workflow mapping | one Master webhook for all AI numbers; department/CSR routing inside n8n **not found in PHP** | none (local) | none yet (separate workflow "for the future") |
| Assigned WhatsApp numbers | numbers whose `automation_mode = 'ai'` | numbers whose mode is `rules` (the default) | numbers Hira's user may access (`agent_channels`) |
| Capabilities | answer customers, basic troubleshooting, follow-ups, escalate to a human (`escalated` event, pause on takeover) | greet, keyword answers, away message | take over assigned conversations, follow-ups, resolve |
| Enabled flag | `ai_agents.status` | same | n/a |
| Connection (today) | "Connected" if n8n configured **and** one number is in AI mode — **configuration only** | "Connected" if Automation is on **and** one number is in Rules mode — **configuration only** | would be "Waiting for first report" (Offline): nothing reports as Hira |
| Execution history | `ai_agent_tasks` per customer message: queued → running → completed / failed, with refs and events (implemented) | one task per automatic reply (implemented) | `hira_csr_cases` / activity (test-only) |
| Success/failure stats | computed from `ai_agent_tasks` (today, 7 days, all-time, rate, average time) | same | none in `ai_agents` |
| Current task / last activity | from `ai_agent_tasks` | same | n/a |
| Error logs | `n8n_outbox.last_error` / `last_http_status`, `api_logs` (in/out), `storage/logs/app-*.log` | app log, task `error` | `hira_csr_notifications` (mock) |

## What is operational and what is incomplete

**Operational (verified locally with test doubles, never against real Meta/n8n):**
* CSR Agent: inbound message is queued to `n8n_outbox` once (deterministic event id), delivered by the cron worker with retry and back-off, reply accepted only with the shared secret, task recorded and closed, AI paused on human takeover, per-number mode switch. (Acceptance tests 24, 30, 46.)
* Rules Assistant: greeting, keyword and away replies run only on numbers in `rules` mode; each reply is recorded as a task.
* Hira handover (separate module): assignment via `ConversationService::assign()`, pause via `N8nService::pauseAi()`, both confirmed by reading back; only mock notification.

**Incomplete or unverified:**
* No real end-to-end run (customer phone → Meta → inbox → n8n → Claude → reply) has been verified.
* Master AI Automation: contents, model, prompt, department routing, Gmail handover are **not inspected** (no export).
* "Connected"/"Available" for the two built-ins rests on configuration (finding 4).
* Hira: not an AI employee in code; no real WhatsApp notifier; her module is uncommitted and off by default; production state unknown.
* The two extra production agents are unknown.
* No agent has a heartbeat except external n8n agents; built-ins have none.

## Read-only queries for you to run on production (I did not)

Run in phpMyAdmin or the mysql client; they select no tokens or secrets. Review the output before sharing (error texts may contain URLs).

```sql
-- 1. every AI employee (no callback or secret columns)
SELECT id, slug, name, role, department, model, platform, source, status, last_seen_at, created_at FROM ai_agents ORDER BY sort, id;
-- 2. execution history and statistics per agent
SELECT a.id, a.name, COUNT(t.id) tasks, SUM(t.status='completed') ok, SUM(t.status='failed') failed, SUM(t.status IN ('queued','running','needs_approval')) open_tasks, MAX(t.created_at) last_task
  FROM ai_agents a LEFT JOIN ai_agent_tasks t ON t.agent_id=a.id GROUP BY a.id ORDER BY a.sort, a.id;
-- 3. recent failures
SELECT agent_id, title, LEFT(error,200) error, created_at FROM ai_agent_tasks WHERE status='failed' ORDER BY id DESC LIMIT 20;
-- 4. which WhatsApp number runs which mode
SELECT id, channel_name, is_active, automation_mode FROM whatsapp_channels ORDER BY id;
-- 5. n8n delivery health
SELECT status, COUNT(*) n, MAX(created_at) latest, MAX(LEFT(last_error,150)) sample_error FROM n8n_outbox GROUP BY status;
-- 6. is there a Hira user, and may she reply
SELECT u.id, u.name, u.status, r.name role, u.presence, u.last_seen_at FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.name LIKE '%Hira%';
```

## Proposed next phases (not started)

1. Decide Hira's nature; if human, show her as a *human CSR* (not an AI card) with her own availability from `users.presence`.
2. Make Connected/Available for built-ins evidence-based: last successful task / outbox delivery inside a time window, otherwise Offline with the reason; keep configuration as a separate, labelled "Configured" fact.
3. Per-agent detail page for the three (numbers, last 20 executions, errors, evidence timestamps).
4. Real end-to-end test on staging with a test phone; Master workflow export for review.
