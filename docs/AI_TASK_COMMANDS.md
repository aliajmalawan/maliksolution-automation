# AI Task Command Center

Administrators give the AI team an instruction (text, voice, or both) on **AI Employees → Command Center**.
This page documents the lifecycle, the n8n contract and what the owner must set up in n8n.
Nothing here is verified against a real n8n or production yet: it was tested only against a local test double
(`tests/mock_n8n.php`). See "Before you rely on it" at the end.

## 1. Lifecycle

```
Draft ──send──▶ Queued ──n8n accepts──▶ (still Queued, "delivered") ──n8n reports──▶ Running ──▶ Completed
   │              │ ▲                                                              ├─▶ Awaiting approval ─▶ Running …
   │              │ └── retry (backoff)                                            └─▶ Failed ──Retry──▶ Queued (run 2…)
   └─ cancel ─────┴──────────────── Cancelled (also from Running / Awaiting approval)
```

| Status | Meaning | Set by |
|---|---|---|
| Draft | Saved, nothing sent, no AI employee task exists | administrator ("Save draft") |
| Queued | Saved and waiting to be delivered or started | PHP on submit / retry |
| Running | n8n reported `running` | n8n |
| Awaiting approval | n8n reported `needs_approval` | n8n |
| Completed | n8n reported `completed` **with a stored result and an execution id** | n8n, verified by PHP |
| Failed | n8n reported `failed`, delivery was rejected, or 6 delivery attempts failed | n8n / PHP |
| Cancelled | Cancelled by an administrator | administrator |

**A task never shows Completed without a verified result.** Three independent guards:
1. `/api/n8n/agent-task` answers 422 (`result_required`) to `completed` unless `output` and `execution_id` are present (this report or already stored).
2. A cancelled or draft task cannot be moved by n8n (409).
3. The list API shows a "completed" task whose stored output is empty as **Failed**, with the reason.

Delivery is separate from execution: `dispatch_status` is `pending → sending → sent` (or `retry`, `not_configured`, `failed`).
"Delivered to n8n" does **not** mean running; the task stays Queued until n8n reports.

## 2. Pieces

| Piece | Where |
|---|---|
| Tables | `ai_task_requests` (migration `027_ai_task_commands.php`) and `ai_task_approvals` (migration `028_ai_task_approvals.php`); rollbacks in `database/rollback/` |
| Service | `app/Services/AiTaskCommandService.php` |
| Endpoints | `app/Controllers/AiTaskCommandController.php`, routes in `routes/web.php` |
| Execution record | the task row in `ai_agent_tasks` (`external_id` = the command UUID), so the task board, events and refs work unchanged |
| Retry worker | `AiTaskCommandService::dispatchDue()` called from `cron/process_webhooks.php` (every minute) |
| UI | `resources/views/ai/_command_center.php`, `public/assets/js/command-center.js` |
| Tests | `tests/ai_task_requests.php` (153 checks) |

### Endpoints (session + CSRF, JSON)

| Method / path | Permission | Purpose |
|---|---|---|
| `POST /ai-employees/command` | `automation.manage` | multipart or JSON: `instruction`, `audio`, `agent_id`, `department`, `draft`, `idempotency_key` |
| `GET /ai-employees/commands` | `reports.view` or `automation.manage` | the caller's recent commands |
| `POST /ai-employees/command/cancel` · `/retry` · `/submit` · `/assign` | `automation.manage` | `id` (`/assign` also `agent_id`) |
| `GET /api/n8n/command-audio` | none (signed link) | n8n downloads a recording; HMAC-SHA256, 30 min |

## 2b. Task Board

`/ai-employees/command-tasks` (permission `automation.manage`; instructions and results are execution details) lists every Command Center task with tabs: All tasks, Drafts, Queued (including Pending assignment), Running, Awaiting approval, Completed, Failed and Cancelled. Tab counts come from the same status rules as the tasks themselves (a "completed" task without a stored result is counted as Failed). Filters: search (description, task ID, submitter), AI employee, department, submission dates; 25 per page.

Each row: task ID, description, AI employee, department, submitted by, submission date, status, start time, completion time, and the result or the error. `/ai-employees/command-tasks/view?id=` is the detail page: full description, routing decision, delivery state to n8n, the verified result with its n8n execution id, error details, and the **execution history** (submitted, routed, accepted by n8n, then every step the AI employee reported). Cancel, Retry, Send (drafts) and Assign (pending) work from there. Limitation: per-attempt delivery detail is not stored, only the attempt count and the last delivery error.

## 2c. Approvals

When n8n reports `needs_approval` the task shows **Awaiting approval** and stays pending until an administrator decides on its page (`POST /ai-employees/command/decide`, permission `automation.manage`, CSRF-protected; the existing task-drawer button uses the same path):

| Decision | Effect | Reason required |
|---|---|---|
| Approve | back to **Running**; n8n continues. The click does **not** complete the task: only n8n's result (`output` + `execution_id`) can | no |
| Request changes | back to Running with the note; n8n revises and reports `needs_approval` again | yes |
| Reject | task **Cancelled** (error: "Rejected by NAME: reason"); n8n can no longer report on it | yes |

Backend rules: the task must still be waiting (row-locked: two people cannot both decide, the second gets 422); while it is waiting n8n cannot move it on itself (`completed` / `running` → 409 `approval_pending`; `failed` is still allowed). Every decision is stored in `ai_task_approvals` (migration 028: approver id + name snapshot, timestamp, note, run) and audit-logged; the task page shows the **Approval history** (all rounds, in order) and whether n8n was told.

n8n is told with an `ai.task.decision` event on the same AI-task webhook (same signature headers, stable `event_id`, same retry/backoff, max 6 attempts); it can also read the decision with `action: get` on `/api/n8n/agent-task` (`decision`: `approved` / `rejected` / `changes`).

**Four-eyes rule (enforced on the backend).** The person who submitted a task can never approve it: `decide` answers `403` with `reason: self_approval`, nothing is recorded as approved, the attempt is audit-logged (`ai.command_self_approval_refused`) and the task stays Awaiting approval. The same check protects the older task-drawer button (it calls the same function). It applies to super administrators too. The submitter may still **request changes** or **reject** their own task (both only stop or send it back); a *different* administrator (`automation.manage`) must give the approval. The task page shows the submitter no Approve button and says why. Consequences to plan for: with a single administrator account nobody can approve Command Center tasks (a second admin is needed), and tasks that were not submitted from the Command Center (reported by n8n on its own) have no submitter, so the rule does not apply to them. A rejected task is Cancelled: n8n cannot start or complete it (409), it cannot be approved afterwards and Retry refuses it.

## 3. Routing

Routing uses the real, configured departments (`ai_departments`) and the real employees (`ai_agents`: status, department, role, description, responsibilities). Nobody is picked at random.

Configured departments (seeded by 019 and 029): Customer Support, Technical Support, Sales, Marketing, Social Media, Engineering, General Administration. **Technical Support** and **General Administration** (migration 029) are department rows only: **no AI employee exists in them**, none was invented. They show as Planned; a task for them waits in Pending assignment ("No enabled AI employee in Technical Support yet …") until you hire and enable an employee there whose role, responsibilities or description fit. Their routing words are in `DOMAINS` below. Acceptance test 47 now asserts the seven departments.

Order of decisions:
1. **A chosen employee** is used; if they cannot take work (built-in, planned, paused, planned department) the submit is refused (422), never silently replaced.
2. **A chosen department** (locked or unknown → 422): its only enabled employee, or the best capability match inside it.
3. **Automatic:** the words of the instruction are matched against each department's domain (`DOMAINS` in `AiTaskCommandService`: refund/complaint → Customer Support, quote/lead → Sales, error/login/printer → Technical Support, bug/api/deploy → Engineering, newsletter/campaign → Marketing, meeting/report/invoice → General Administration, instagram/caption → Social Media). The department must win clearly. Inside it, one employee → that employee; several → capability match (role, responsibilities, description); otherwise n8n chooses among exactly that department's employees. If the guessed department has nobody, every employee's capabilities are checked before giving up.
4. **Several equally good matches** → `orchestrator`: n8n receives `routing.candidates` (only those, with role and responsibilities) and the first of them that reports is recorded. An employee outside the routed department, a planned/paused one or a built-in one is refused (409).
5. **Nobody suitable → Pending assignment.** The task is saved as Queued with `dispatch_status = unrouted`, shown with a dashed "Pending assignment" badge and the reason; it is **not** sent to n8n and has no AI employee task. The cron worker re-checks it every minute and routes it when a suitable employee becomes enabled. An administrator can also assign it by hand (`POST /ai-employees/command/assign`, permission `automation.manage`), or cancel it. n8n cannot report on a pending task (409).

## 4. n8n contract (version 1)

PHP → n8n: `POST N8N_AI_TASKS_WEBHOOK_URL`, headers `X-Awan-Event-Id` (stable per run: n8n can de-duplicate), `X-Awan-Event-Type: ai.task.created`,
`X-Awan-Timestamp`, `X-Awan-Attempt`, and `X-Awan-Signature: <N8N_WEBHOOK_SECRET>` (same Header Auth style as the Master workflow). Nora AI is the exception: her own webhook gets `X-Awan-Delivery-Token` instead and never the shared secret, see `docs/NORA_AI_TASKS.md` §3.

```json
{ "contract_version": 1, "event_id": "…", "event_type": "ai.task.created", "occurred_at": "…",
  "task": { "id": "<uuid>", "external_id": "<uuid>", "title": "…", "instruction": "…", "input_type": "text|voice|mixed", "run": 1,
            "has_audio": false, "audio_url": null, "audio_mime": null },
  "agent": { "slug": "…", "name": "…", "department": "…", "role": "…" } ,
  "routing": { "method": "selected|department|keyword|orchestrator", "reason": "…", "department": "…", "candidates": [ … only when agent is null … ] },
  "requested_by": { "id": 1, "name": "…" },
  "report": { "url": "https://…/api/n8n/agent-task", "header": "X-Awan-Signature" } }
```

n8n → PHP: the existing `POST /api/n8n/agent-task` (Header Auth), once per state change:

```json
{ "agent": "<agent slug>", "external_id": "<task.external_id>", "status": "running" }
{ "agent": "…", "external_id": "…", "status": "needs_approval", "note": "…" }
{ "agent": "…", "external_id": "…", "status": "completed", "output": "<the result>", "execution_id": "<n8n execution id>", "workflow_id": "…" }
{ "agent": "…", "external_id": "…", "status": "failed", "error": "…" }
```

Delivery retries: a 2xx = accepted. 4xx (except 408/425/429) = permanent → Failed. Anything else retries after 1, 2, 5, 15, 30 min;
after 6 attempts → Failed. Administrators can Retry a failed task (max 5 times); each retry is a new `run` with a new `event_id`.

Voice: see section 4b. Server side, a recording is validated by content (webm / ogg / mp3 / wav / m4a, max 10 MB), stored under `storage/ai-commands/` (outside the web root, git-ignored) and handed to n8n as a signed link; PHP itself does not transcribe.

## 4b. Voice commands (browser)

The microphone button works in two layers, chosen from what the browser supports (the page says which, before anything is pressed):

| Browser | What happens |
|---|---|
| Recording + speech recognition (Chrome, Edge, Safari) | Speak: the words appear live **in the instruction box**, which is the editable transcript. Fix them, then Send. The audio is **not** sent unless you tick "Also send the recording with the text". Language selectable (English, Urdu, Hindi, Arabic). |
| Recording only (e.g. Firefox) | A clear notice says speech-to-text is not supported; you can still record, and the recording is sent for n8n to transcribe, or type. |
| Neither / page not on https | The microphone button is disabled and the reason is shown. |

Messages cover: permission blocked (with how to fix it), no microphone, microphone in use, no speech heard, speech service needs internet, language not supported, recording too short (<1 s), too large (>10 MB), stopped after 5 minutes, and "press Stop first" when sending mid-recording. Sending text, a transcript, a recording, or both reuses the normal submit path (same validation, idempotency and routing).

**Privacy:** browser speech recognition is performed by the browser vendor's service (Chrome and Edge send the audio to their servers). Tell staff before they dictate anything confidential, or use a typed instruction.

**Tested vs not tested:** `node tests/command_center_voice.js` (39 checks) runs the real script in a stubbed browser: support detection, every error message, transcript merging and the dictation wrapper with a fake recogniser. `tests/ai_task_requests.php` covers submission of transcripts and recordings. **Not testable here** (needs a person and a real browser): the microphone permission prompt, the real speech service and its accuracy (including Urdu), and recording on Safari/iOS. Manual check on staging: (1) allow the mic and dictate in Chrome, edit, send; (2) block the mic and confirm the message; (3) open in Firefox and confirm the "not supported" notice and that recording still sends; (4) open over plain http and confirm the button is disabled with the reason.

## 5. What the owner must do in n8n (not done by this change)

1. Create a **new** workflow "AI Task Orchestrator" with a Webhook node (POST, Header Auth `X-Awan-Signature` = `N8N_WEBHOOK_SECRET`, respond immediately with 200).
   It must **not** be the Master webhook (`awan-inbox-csr-events`): PHP refuses that URL.
2. If `has_audio`: HTTP Request node GET `task.audio_url`, then your speech-to-text node.
3. If `agent` is null: choose one of `routing.candidates` (LLM or rules).
4. Report `running` to `report.url`, do the work, then report `completed` with `output` **and** `{{$execution.id}}` as `execution_id` (or `failed` with `error`).
5. Put the URL in the server `.env` as `N8N_AI_TASKS_WEBHOOK_URL`. This repository never touches the production `.env`, n8n or its workflows.

## 6. Before you rely on it

- Apply migration 027 on staging first (and decide the migration number: 021–026 exist in other branches). Rollback: the `.sql` above.
- `ready()` is false until 027 is applied: the page shows "Setup needed", submitting returns 503, nothing is lost or faked.
- Without `N8N_AI_TASKS_WEBHOOK_URL` tasks are saved and stay **Queued** ("n8n not connected"); they are retried automatically once it is set.
- Run one real task end to end on staging (text, then voice) before using it in production.
