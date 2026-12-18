# n8n integration audit (AI Employees)

Scope: the PHP side of the n8n integration and how AI Employees tasks use it. Method: code reading plus the local test doubles
(`tests/mock_n8n.php`, `tests/ai_task_requests.php`, acceptance tests 44–49). **No live n8n, production DB or customer API was contacted.**

## What could NOT be verified (missing dependencies)

| Missing | Effect |
|---|---|
| Workflow exports (JSON) of **Master AI Automation**, Workflow A, Workflow B, Hira CSR, Sales: none are in any worktree | Cannot confirm what the Master does with an event, whether it reports to `/api/n8n/agent-task`, whether it sends `execution_id`, or how it routes between CSR / Sales / Hira |
| Read access to the live n8n (`N8N_API_URL` / `N8N_API_KEY` are not set for this work, and calling live n8n is out of bounds) | Cannot list workflows, check active state or execution history |
| A workflow that **accepts** `ai.task.created` | No n8n workflow consumes Command Center tasks yet. Until the owner builds or points one, tasks stay Queued ("n8n not connected") |

Everything below is therefore "verified in PHP / against a test double", not "verified end to end".

## Findings

| Area | Result | Evidence |
|---|---|---|
| Task forwarding | **Message flow:** existing, unchanged (`message.received` → Master webhook `awan-inbox-csr-events`, outbox + retry). **Command Center:** new, separate webhook `N8N_AI_TASKS_WEBHOOK_URL`; PHP refuses the Master URL | `N8nService`, `AiTaskCommandService::config()`; tests "Connection configuration" |
| Authentication | Shared secret in `X-Awan-Signature`, constant-time compare, both directions; wrong secret → 401 | `N8nController::authenticatedJson`; tests |
| Agent routing | Selected / department / keyword / orchestrator in PHP; for unrouted tasks n8n picks and PHP validates the employee (enabled, not built-in, not planned/paused) | `AiTaskCommandService::route()`, `handleApi`; tests "Routing", "n8n reports" |
| Task execution | Happens in n8n only. PHP records state from reports. **Not verifiable without the workflow** | — |
| Callback handling | `/api/n8n/agent-task` unchanged contract; command tasks add rules (cancelled/draft → 409, wrong agent → 409). Approval callbacks (`callback_enc`) stay off unless `AI_N8N_CALLBACKS=true` | tests |
| Result storage | `output` + `execution_id` stored on `ai_agent_tasks` / `ai_agent_task_refs`; Completed refused without both | tests |
| Error handling | Delivery: 4xx permanent, else backoff; Failed with readable error; n8n `failed` stored with its error | tests "Delivery failures" |
| Duplicate prevention | Submit: idempotency key. Delivery: stable `event_id` per run (n8n must de-duplicate on it). Reports: upsert on `(agent_id, external_id)`; refs unique | tests |
| Retry handling | Backoff 1/2/5/15/30/60 min, max 6 attempts, then Failed; manual Retry max 5, new run + new `event_id` | tests |

## Known gaps / risks (not fixed: need your decision)

1. **No at-least-once guarantee from n8n's side.** If n8n accepts (200) and then never reports, the task stays **Queued** forever. There is no timeout that fails it. A "stuck > N hours" rule is a small additive change; I have not added it.
2. **Duplicate execution risk:** if n8n accepts but the 2xx is lost (timeout), PHP retries with the same `event_id`; only n8n can de-duplicate. The workflow must check the Event Id.
3. **Master is untouched by design.** Routing tasks through the Master would mean editing a protected workflow (forbidden without separate approval) and PHP currently rejects the Master URL on purpose. If you want the Master to handle `ai.task.created`, that needs your explicit approval and the Master export first.
4. The `X-Awan-Signature` secret is shared by Master and the AI-task webhook (same Header Auth). A separate secret would limit the blast radius; not done to keep one credential.

## To complete the integration (owner actions)

1. Provide exports (or read-only access) of Master, A, B, Hira and Sales so routing and reporting can be checked for real.
2. Decide: separate "AI Task Orchestrator" workflow (current design) **or** approve a Master change.
3. Build/point the workflow per `AI_TASK_COMMANDS.md` §5, set `N8N_AI_TASKS_WEBHOOK_URL` on staging, run one text and one voice task end to end.
