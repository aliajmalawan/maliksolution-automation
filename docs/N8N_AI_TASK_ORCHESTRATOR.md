# n8n — "AI Task Orchestrator" workflow specification

Status: **specification only. The workflow does not exist yet and was not created or tested in n8n** (no n8n access, no workflow exports were available). Everything below is derived from the PHP code in this repository (`AiTaskCommandService`, `N8nController`, `AiAgentService::handleApi`, `N8nService`). Anything that says *supply* is a value only the owner has.

## 0. Rules

* This is a **new, separate** workflow. It must **not** be the Master AI Automation, must not reuse the Master webhook path (`awan-inbox-csr-events`) and must not contain a WhatsApp trigger. PHP refuses the Master URL for this feature (`N8N_AI_TASKS_WEBHOOK_URL` is its own setting).
* Master AI, Workflow A, Workflow B, Hira CSR, CSR/Sales workflows and the WhatsApp webhook are **not touched** and are not required to change.
* The orchestrator only does what the task asks and reports back; it never sends customer messages on its own. Any step that would contact a customer must be a separate approval step (`needs_approval`).

## 1. Values to supply (not in this repository)

| Value | Where it comes from |
|---|---|
| Webhook path of the new workflow, and its **Production** URL | n8n → goes into the server `.env` as `N8N_AI_TASKS_WEBHOOK_URL` (https only) |
| Header Auth secret | the existing `N8N_WEBHOOK_SECRET` (same value PHP already uses for `X-Awan-Signature`). Minimum 16 characters. Never paste it in chat, tickets or the workflow JSON; create it as an n8n *Header Auth credential* |
| Report URL | arrives in every request as `report.url` (`https://<host>/api/n8n/agent-task`); do not hard-code it |
| Speech-to-text node / credential (voice tasks) | owner's choice; PHP does not transcribe |
| LLM / tool credentials the agents use | owner's n8n credentials |

## 2. Input contract (PHP → n8n)

`POST <N8N_AI_TASKS_WEBHOOK_URL>`, `Content-Type: application/json`, timeout 15 s on the PHP side (connect 5 s).

Headers:

| Header | Meaning |
|---|---|
| `X-Awan-Signature` | the shared secret itself (see §3) |
| `X-Awan-Event-Id` | stable per task run: the **de-duplication key** |
| `X-Awan-Event-Type` | `ai.task.created` or `ai.task.decision` |
| `X-Awan-Timestamp` | unix seconds at send time |
| `X-Awan-Attempt` | delivery attempt number (1…6) |

Body, `ai.task.created` (contract version 1):

```json
{ "contract_version": 1, "event_id": "…", "event_type": "ai.task.created", "occurred_at": "2026-12-17T10:00:00+05:00",
  "task": { "id": "<uuid>", "external_id": "<uuid>", "title": "…", "instruction": "…", "input_type": "text|voice|mixed", "run": 1,
            "created_at": "…", "has_audio": false, "audio_url": null, "audio_mime": null },
  "agent": { "slug": "…", "name": "…", "department": "…", "role": "…" },
  "routing": { "method": "selected|department|keyword|orchestrator", "reason": "…", "department": "…", "candidates": [ { "slug": "…", "role": "…", "responsibilities": "…" } ] },
  "requested_by": { "id": 1, "name": "…" },
  "report": { "url": "https://<host>/api/n8n/agent-task", "header": "X-Awan-Signature" } }
```

`agent` is `null` only when `routing.method = "orchestrator"`: the workflow must choose **one of `routing.candidates`** (never anyone else; PHP answers 409 `wrong_department` / planned / paused otherwise).

`ai.task.decision` (sent after an administrator approved / rejected / asked for changes): `{ contract_version, event_id, event_type: "ai.task.decision", occurred_at, task: { id, external_id, run }, agent: { slug, name } | null, decision: "approved" | "rejected" | "changes", note, decided_by: { id, name }, decided_at, next: "<what to do>" }`. Same headers as above; `event_id` is stable per decision, so retries are safe to de-duplicate.

## 3. Authentication and `X-Awan-Signature`

* **Generation (PHP → n8n):** the header value is exactly the configured `N8N_WEBHOOK_SECRET`. It is **not an HMAC** of the body; it is a shared credential (n8n *Header Auth*, header name `X-Awan-Signature`). Because the secret travels in a header, the webhook must be HTTPS only; PHP refuses plain http outside tests, and refuses URLs with embedded credentials.
* **Verification (n8n side):** configure the Webhook node with *Authentication: Header Auth* so n8n rejects any other value with 401 before the workflow runs. Do not log the header.
* **Verification (PHP side, n8n → PHP):** `N8nService::verifySignature` compares the received header to the secret with `hash_equals` (constant time). Missing or wrong → `401`, logged without the value. Secret not configured on the server → `503`.
* **Audio link** (`task.audio_url`): the one place an HMAC is used: `sig = HMAC-SHA256(secret, "<uuid>|<exp>")` in the query string, valid until `exp` (short-lived). Fetch it with a plain GET; it needs no header.
* Replay: the signature does not contain a timestamp, so replay protection is **idempotency**, not time: see §4. `X-Awan-Timestamp` is informational; n8n may reject events older than, say, 10 minutes.

## 4. Task ID and idempotency

* `task.external_id` (= `task.id`, a UUID) is the identity of the task in **both** systems. Reports to PHP use it; PHP stores them against `ai_agent_tasks(agent_id, external_id)` which is unique, so repeating a report is safe.
* `X-Awan-Event-Id` is stable for one run of one task, so PHP may deliver the same event more than once (retries). The workflow must treat a repeated `event_id` as already handled: e.g. keep a data-table / static-data entry `event_id → execution id`, and on a repeat return `200` without doing the work again.
* A manual Retry in the UI creates a new `run` with a new `event_id` for the same `external_id`.

## 5. Agent routing inside the workflow

1. If `agent` is not null: route to that agent's branch by `agent.slug` (a Switch node on `agent.slug`). The slug list is the `slug` column of `ai_agents` (see the AI Employees page). A slug without a branch must **report `failed`** with a clear error, not be dropped.
2. If `agent` is null: choose among `routing.candidates` only (LLM or rules); from then on use the chosen `slug` in every report.
3. Do not re-route to another department. PHP rejects reports from an employee outside the routed department.
4. Existing agent integration points: the agents' own workflows (CSR, Sales, Hira, …) are **called, not replaced**: use *Execute Workflow* / HTTP to their existing entry points only if the owner approves that call and supplies the entry point. Until then the orchestrator may only run self-contained, internal steps (summarise, draft, plan) and must say so in `output`.

## 6. Execution and callback

Respond to the webhook **immediately** with `200` (Respond to Webhook node, `{"accepted": true, "event_id": "<id>"}`) and do the work afterwards; PHP treats any 2xx as "accepted" and waits for reports.

Callback: `POST report.url`, header `X-Awan-Signature: <secret>`, JSON body, once per state change:

```json
{ "agent": "<slug>", "external_id": "<task.external_id>", "status": "running" }
{ "agent": "<slug>", "external_id": "…", "status": "needs_approval", "note": "what needs a human decision" }
{ "agent": "<slug>", "external_id": "…", "status": "completed", "output": "<the result, non-empty>", "execution_id": "{{$execution.id}}", "workflow_id": "{{$workflow.id}}" }
{ "agent": "<slug>", "external_id": "…", "status": "failed", "error": "<readable reason, no secrets>" }
```

Rules enforced by PHP (the workflow must respect them):

* `completed` **requires** a non-empty `output` and an `execution_id`, otherwise `422 result_required` and the task stays unfinished (a task never shows Completed without a verified result).
* While a task waits for approval, n8n cannot move it on: `running` / `completed` → `409 approval_pending`. Wait for the `ai.task.decision` event (or read it with `action: get`), then continue only on `approved`; on `changes` revise and report `needs_approval` again; on `rejected` stop.
* Four-eyes: the person who submitted a task can never be the one who approved it; the workflow does not need to check this but should not assume an approval comes from the submitter.

## 7. Responses from PHP the workflow must handle

| HTTP | `reason` | Meaning / action |
|---|---|---|
| 200 | – | accepted |
| 401 | – | wrong/missing `X-Awan-Signature`: fix the credential, do not retry blindly |
| 404 | – | unknown agent slug: fail the run, tell the owner |
| 409 | `cancelled` | an administrator cancelled the task: **stop the run** |
| 409 | `approval_pending` | wait for the decision event |
| 409 | `wrong_agent` / `wrong_department` / `planned` / `paused` | routing mismatch: stop, report nothing further |
| 409 | `draft`, `pending_assignment` | task not dispatched yet: should not happen, stop |
| 422 | `result_required` | resend `completed` with `output` + `execution_id` |
| 503 | – | PHP side not configured: retry later |

## 8. Timeouts and retries

* PHP → n8n: connect 5 s, total 15 s. 2xx = accepted. `4xx` (except 408/425/429) = **permanent**, task becomes Failed with n8n's status. Everything else retries after 1, 2, 5, 15, 30 min; after 6 attempts the task is Failed ("Could not reach n8n after 6 attempts"). An administrator can Retry (max 5 times).
* n8n → PHP: the workflow should retry a report on network errors / 5xx up to 3 times with backoff (n8n node setting *Retry On Fail*), never on 4xx. Reports are idempotent.
* Execution timeout: set the workflow's own execution timeout; on timeout the *Error Workflow* (or an error branch) must report `failed` with a readable error. Without that, the task stays Running until an administrator cancels it — PHP does not time out a running task on its own (known limitation).

## 9. Import-ready node outline

1. **Webhook** — POST, path *supply*, Authentication *Header Auth* (credential: header `X-Awan-Signature`, value = secret), Response *Using 'Respond to Webhook'*.
2. **Respond to Webhook** — 200 `{"accepted": true}` (placed right after a *De-duplicate* check: Code/Data-table lookup of `X-Awan-Event-Id`; a repeat responds 200 and ends).
3. **If `task.has_audio`** → HTTP Request GET `task.audio_url` (binary) → speech-to-text node *(supply)* → set `instruction` to transcript (+ typed text).
4. **If `agent` is null** → choose a `slug` from `routing.candidates`.
5. **HTTP Request** — report `running` (URL from `report.url`, header credential).
6. **Switch on `slug`** → one branch per agent (internal steps only until the owner approves calls to existing workflows).
7. **(Optional) approval gate** → report `needs_approval`, then *Wait* node resumed by the `ai.task.decision` event.
8. **HTTP Request** — report `completed` (`output`, `execution_id = {{$execution.id}}`).
9. **Error branch / Error Workflow** — report `failed` with a sanitised message.

Nothing in this outline reads or writes the production `.env`, the Master workflow, WhatsApp credentials or customer data.

## 10. How to verify it (needs n8n access; not done here)

1. In staging, set `N8N_AI_TASKS_WEBHOOK_URL` and the secret; submit a text task to one agent; confirm *Queued → Running → Completed* with the result and execution id on the task page.
2. Resubmit the same event (replay) → no second execution.
3. Submit a task that needs approval; approve it as a **second** administrator; confirm it continues; reject another and confirm it stops.
4. Stop n8n; submit; confirm the task shows delivery retries and finally Failed with Retry available.
5. Voice task: confirm the audio link downloads and the transcript is used.
Until these have been run against a real n8n, the integration is **specified, not verified**.
