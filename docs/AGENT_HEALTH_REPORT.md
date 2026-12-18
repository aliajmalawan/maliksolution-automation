# Verified health report (n8n AI employees, e.g. Hira)

Approved change to the `/api/n8n/agent-task` contract: **one new, additive action `health`**. Existing actions (`task`, `log`, `get`, `heartbeat`), the controller and the authentication are unchanged.

## Why
An AI employee record that is merely "active" proves nothing. A heartbeat only proves that someone holds the shared secret. An agent that must show real evidence (Hira) is
**Connected only while it has a recent, passing health report**.

## Which agents must report
* Agents whose slug is in the setting `health_required_slugs` (default `hira-csr-agent`), and
* any n8n agent that has sent a health report at least once.

Built-in agents (CSR Agent, Rules Assistant, Follow-up Agent) and other n8n agents keep the previous behaviour (heartbeat or task report = "Reporting"). To require it for another agent, add its slug to that setting.

## Request (same URL and header as task reports: `POST /api/n8n/agent-task`, `X-Awan-Signature`)
```json
{ "agent": "hira-csr-agent", "action": "health", "agent_id": 62,
  "execution_id": "{{ $execution.id }}", "version": "v1",
  "checks": { "workflow_active": true, "whatsapp_mapped": true, "takeover_respected": true, "duplicate_guard": true, "callback_ok": true },
  "detail": "optional note, max 200 chars" }
```
* `agent_id` is the number shown on the agent's page (the `id` in `/ai-employees/view?id=`); it must match the agent named in `agent`.
* **Only an explicit JSON `true` counts.** A missing check, `"true"`, `1` or `false` is a failure.
* `callback_ok` is required only when the agent has a callback URL configured.
* What each check must really test inside the workflow:
  * `workflow_active`: the workflow is active and the report comes from a real execution.
  * `whatsapp_mapped`: the number/phone mapping it uses resolves a real number of this inbox.
  * `takeover_respected`: it calls `csr_context` and stops when `ai_may_reply` is false (AI paused / human took over).
  * `duplicate_guard`: it checks `already_handled` / the message id before answering.
  * `callback_ok`: its callback URL answers.
* Send it every 15–60 minutes (a scheduled trigger). A passing report is valid for **6 hours**.

## What the server verifies itself (the sender cannot fake these)
`agent_id_match` (the id sent is this agent), `agent_active` (status is Active, not paused/planned), `ai_number_ready` (at least one active WhatsApp number is in AI mode). The server decides `healthy`; the sender's opinion is never trusted.

## Response
`200 {"ok":true,"agent":"…","healthy":true|false,"failed":["…"],"duplicate":false,"valid_for_seconds":21600}`
`401` bad secret · `404` unknown agent · `409` planned agent · `422` bad `execution_id` · `503` migration 034 not applied.
The same `execution_id` is stored once (`duplicate:true` afterwards).

## What the dashboard shows
| State | Meaning |
|---|---|
| Waiting for first health report | no report yet (heartbeats and task reports do **not** make the agent Connected) |
| Health check failing: … | the last report failed; the failed checks are listed |
| Health report is stale | the last passing report is older than 6 hours |
| Connected · health verified | the last report passed and is fresh |

The agent's page has a **Health report** panel (checks, ✅/❌, which ones the server checked, workflow version, execution id, and the JSON n8n must send).
A change between pass and fail is written to the agent's activity log; only the latest ~100 reports are kept.

## Database
Migration `034_agent_health_reports.php` → `ai_agent_health` (no foreign keys). Rollback `database/rollback/034_agent_health_reports_down.sql` (run first, before 033).

## Not covered
* The checks inside n8n are only as honest as the workflow that sends them. This system verifies the id, the agent state and the number set-up; whether the WhatsApp number mapping, duplicate guard and takeover really work still has to be proved by a real end-to-end test with a customer message.
* No Hira workflow exists in the repository; none was invented. Nothing was sent to n8n or tested against the live system.
