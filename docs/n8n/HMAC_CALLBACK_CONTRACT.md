# n8n → Inbox callback HMAC — contract, migration 039, rollout and rollback

Status: **PHP side implemented and tested locally. Nothing deployed. n8n workflows, credentials, production `.env`, production database and Git were not touched.** The n8n nodes in §4 are the specification for the (separately approved) n8n change; they have not been added to any workflow.

Approved decisions (owner): replay protection with a dedicated table, 10 minutes (Option B); *Report Stuck Failed* is the fourth signed callback; transport headers `X-Awan-Timestamp`, `X-Awan-Event-Id`, `X-Awan-Callback-Signature`; mode variable `N8N_AI_TASKS_CALLBACK_HMAC=off|optional|required`; rollout off → optional → required; the shared-secret Header Auth stays during the transition; only `agent=nora-ai-csr` + `action=task` is affected. Since contract v2 the recovery callback (*Report Stuck Failed*) is signed with the run it recovers (last section); every other callback stays v1.

## 1. Scope — what is and is not affected

| Request | Behaviour |
|---|---|
| `POST /api/n8n/agent-task`, agent `nora-ai-csr`, action `task` (default when `action` is missing or not a string) | HMAC layer applies (per mode) |
| same endpoint, any other agent (Hira `hira-csr-agent`, `fx-*`, …) | unchanged |
| same endpoint, action `heartbeat`, `health`, `log`, `get` (also for Nora) | unchanged |
| `/api/n8n/reply`, `/api/n8n/action`, WhatsApp/Meta webhooks, Gmail, CSR, Sales, human Hira | untouched (no code change) |
| Header Auth `X-Awan-Signature` | **always checked first, in every mode**. For Nora it must be `N8N_NORA_TASK_SECRET`; the shared `N8N_WEBHOOK_SECRET` is refused for her (see `docs/NORA_AI_TASKS.md` §3) |

The slug is matched the way the database resolves it (case-insensitive, trimmed), so `NORA-AI-CSR` or ` nora-ai-csr ` cannot be used to dodge the check.

## 2. Modes

| `N8N_AI_TASKS_CALLBACK_HMAC` | Nora task callback without `X-Awan-Callback-Signature` | with the header |
|---|---|---|
| `off` (default, also when unset/empty) | accepted (shared secret only) | header ignored, nothing stored |
| `optional` | accepted (transition) | must be valid, otherwise 401 |
| `required` | **401 `missing_signature`** | must be valid |
| any other text (typo) | treated as `required` (a typo must not weaken security) | |

Key: the existing `N8N_AI_TASKS_HMAC_KEY` (≥ 32 chars, ≠ `N8N_WEBHOOK_SECRET`). If a signature is presented (or `required`) and the key is missing/unsafe → **503 `hmac_not_configured`** (fail closed).

## 3. The signed callback

Headers (transport only; the JSON body is unchanged):

| Header | Value |
|---|---|
| `X-Awan-Timestamp` | 10-digit Unix seconds; |now − ts| ≤ 300 s, else 401 `expired_timestamp` (missing/short → `missing_timestamp`) |
| `X-Awan-Event-Id` | the inbound task's `event_id`, `^[A-Za-z0-9._:-]{8,100}$`; **required and non-empty for every v1 callback** (running, completed, needs_approval and failed with execution/workflow ids); an empty or missing id is `401 invalid_event_id`. The recovery callback (`status=failed` with empty/absent `execution_id` **and** `workflow_id`, i.e. Report Stuck Failed) has no event id of its own: it is sent as **contract v2** (see the last section) and names the run it recovers in `X-Awan-Run-Event-Id`; on a v2 request the event-id header must be empty/absent (otherwise `401 invalid_event_id`). A recovery-shaped callback WITHOUT a run id (the old v1 form) is `401 missing_run_id` in `optional` and `required` mode; in `off` mode nothing is checked. |
| `X-Awan-Callback-Signature` | `v1=` + 64 lowercase hex (otherwise 401 `malformed_signature`) |

Signing text — 9 fields joined with `\n`, empty values stay empty strings (separator kept):

```
v1-callback
<timestamp>
<event_id>
<agent>            nora-ai-csr
<external_id>
<status>           running | completed | needs_approval | failed
<execution_id>     '' for running and for the recovery callback
<workflow_id>      '' for running and for the recovery callback
<text>             output (completed, needs_approval) | error (failed) | '' (running)
```

`signature = "v1=" + HMAC_SHA256_HEX(key, text)`. The free text is last and there is only one free-text slot per status, so fields cannot shift into each other. The tag `v1-callback` keeps an Inbox→n8n signature (`v1\n…`) from ever being valid as a callback.

Allowed body keys (anything else is not covered by the signature and is refused, 422 `unsigned_field`; values must be strings, 422 `invalid_field`; other statuses 422 `invalid_status`):

| status | keys |
|---|---|
| running | agent, external_id, status |
| completed, needs_approval | agent, external_id, status, output, execution_id, workflow_id |
| failed (Report Failed and Report Stuck Failed) | agent, external_id, status, error, execution_id, workflow_id (the last two may be absent) |

Verification order: shared secret → mode/applicability (`off`: nothing further; other agents and actions are never checked) → signature header present (`optional`: an unsigned callback is accepted as before; `required`: `401 missing_signature`) → key usable (`503`) → contract version (`X-Awan-Callback-Version` empty/`1`/`2`, anything else `401 unsupported_contract_version`) → ids: v1 needs a valid event id (`401 invalid_event_id`; a recovery-shaped v1 callback is `401 missing_run_id`), v2 (recovery only) needs a valid `X-Awan-Run-Event-Id` and an empty event id (`401 missing_run_id` / `invalid_run_id` / `invalid_event_id`; v2 on any other callback `401 invalid_contract_version`) → timestamp window → signature (`hash_equals`) → **only then** shape (unsigned fields, `422`) → run binding (the event id, or the v2 run id, must belong to the task's current run, otherwise `409 stale_run`; Command Center tasks only) → replay claim → normal processing.

## 4. n8n side (specification, not yet implemented)

For each of the four Report nodes (Report Running, Report Completed, Report Failed, Report Stuck Failed) insert **directly before it** — so the Wait→retry path also passes through them and every attempt gets a fresh timestamp and signature — two nodes, and connect both existing inbound edges to the first:

1. **`Sign Callback · <Phase>`** (Code) builds the body and the signing text from one object, so they cannot diverge. Completed example (running: no execution/workflow/text; failed: `error`; stuck: no event id, execution id, workflow id):
   ```js
   const ev = $('Nora · Task · Validate Event').first().json;
   const pr = $('Nora · Task · Prepare Result').first().json;
   const body = { agent: 'nora-ai-csr', external_id: ev.external_id,
     status: pr.needs_approval ? 'needs_approval' : 'completed',
     output: pr.output, execution_id: String($execution.id), workflow_id: String($workflow.id) };
   const ts = String(Math.floor(Date.now() / 1000));
   const sign_input = ['v1-callback', ts, ev.event_id, body.agent, body.external_id, body.status,
     body.execution_id || '', body.workflow_id || '', body.output ?? ''].join('\n');
   return { json: { body, ts, event_id: ev.event_id, sign_input } };
   ```
2. **`Compute Callback HMAC · <Phase>`** (Crypto): Action *Hmac*, Type **SHA256**, Encoding **HEX**, Value `{{ $json.sign_input }}`, property `hmac`, credential *Crypto account 2* (same key as the task webhook).
3. The Report node: JSON body `{{ JSON.stringify($('Sign Callback · …').first().json.body) }}`; headers `X-Awan-Timestamp` = `…json.ts`, `X-Awan-Event-Id` = `…json.event_id` (the recovery callback sends no event id: it is contract v2, see the last section), `X-Awan-Callback-Signature` = `'v1=' + $json.hmac` (`'v2=' + …` for the recovery callback). Keep *Header Auth account*.

`tests/n8n_callback_sign.js` is a runnable version of the four Code-node bodies (the Crypto node is emulated with `node:crypto`; the real Crypto node has not been run). PHP verifies what that JavaScript signs (see the test report).

## 5. Replay protection and duplicates (migration 039)

* Table `n8n_callback_replays(sig_hash CHAR(64) PRIMARY KEY, seen_at DATETIME)`. Stored: `sha256("callback|" + signature)` only — no signature, key, payload or output.
* After a signature is verified and the body shape is valid, the Inbox `INSERT`s the hash. The primary key makes this atomic: of N concurrent identical requests exactly one insert succeeds (tested with 12 parallel PHP processes). The others get **HTTP 200 `{"ok":true,"duplicate":true}`** and are **not processed**; n8n's classifier treats 2xx as accepted.
* Retention 10 minutes (> the 300 s window, ≈ 2×): a row older than 10 minutes is deleted on sight (targeted delete before insert) and a random 1-in-25 request purges the table. No cron needed.
* A 5xx/exception while processing releases the claim (so the same bytes can be retried); 4xx outcomes (409 cancelled/approval_pending, 422 result_required, …) keep it. Rejected requests (401, 422 from this layer) never consume a claim.
* Store unavailable (e.g. 039 not applied) while a signed callback arrives → **503 `replay_store_unavailable`** (fail closed; n8n treats 5xx as *retry*). Unsigned callbacks in `optional` do not need the store.
* Residual risk: a pure replay inside the same 300 s window of a *different* request is not possible (different bytes ⇒ different signature); an identical replay is answered `duplicate`. Clock skew > 300 s between n8n Cloud and the cPanel server would reject everything (401 `expired_timestamp`).

Response codes (existing ones preserved): 200 processed or duplicate; 401 `missing_signature|missing_timestamp|expired_timestamp|malformed_signature|invalid_signature|invalid_event_id` (n8n's classifier: permanent error, not retried); 422 `unsigned_field|invalid_field|invalid_status`; 503 `hmac_not_configured|replay_store_unavailable`; everything else is the unchanged `handleApi` result (409/422/404 …). No response or log line contains a key, a signature or callback output (log lines carry only the reason code).

## 6. Migration 039

* `database/migrations/039_n8n_callback_replays.php` — `CREATE TABLE IF NOT EXISTS n8n_callback_replays`; additive, idempotent, touches no existing table. Run it with the project's reviewed migration procedure (never `migrate.php` against production without the usual backup and approval). It is only needed before switching to `optional`/`required`; with `off` it is never read.
* Rollback `database/rollback/039_n8n_callback_replays_down.sql`: `DROP TABLE IF EXISTS n8n_callback_replays; DELETE FROM migrations WHERE name='039_n8n_callback_replays.php';` Safe at any time **after** setting the mode back to `off` (or `optional` with no signed callbacks); with the table missing, signed callbacks answer 503.

## 7. Rollout and rollback

| Phase | Action | Rollback |
|---|---|---|
| 0 | local code + tests (done) | — |
| 1 | production code deployed, mode **off** (default; variable may be absent), migration 039 not yet needed | revert patch |
| 2 | apply 039 (backup first) | `039` rollback SQL |
| 3 | staging: add the 8 n8n nodes to the staging workflow only; prove with synthetic callbacks against a **non-production** Inbox/DB | delete the staging nodes |
| 4 | set `optional` (`.env`: one line); add the nodes to the production Master (separate approval); watch `n8n-callback rejected:` lines in `storage/logs` for one week | `.env` → `off`; or remove the n8n nodes |
| 5 | set `required` | `.env` → `optional` |

Order matters: PHP (`off`) → migration → n8n nodes + `optional` → `required`. Never `required` before every Report node signs: every unsigned Nora callback would be 401 and n8n treats that as a permanent error. Changing the mode needs no restart: `env()` parses `.env` once per request (static cache inside one PHP process), so the next request sees the new value. (Verified by reading `app/helpers.php`; not exercised on production.)

## 8. What remains unverified
* The real n8n Crypto node (SHA256/HEX, newline handling, 20,000-character values) and *Header Auth + custom headers* on the HTTP Request node.
* Clock difference between n8n Cloud and the production server.
* Whether `Report Stuck Failed` (recovery schedule) should stay in the production design.

## Contract v2 — the recovery callback names the run it recovers (Nora only)

The recovery callback (*Report Stuck Failed*: `status=failed`, no `execution_id`, no `workflow_id`) used to carry no event id, so a late recovery of an earlier run could fail a task that had since been retried. From v2 the recovery callback is signed **with the run it recovers**; the Inbox compares that run with the task's current run and answers `409 stale_run` when it is not the current one.

```
v2-callback \n timestamp \n '' \n agent \n external_id \n status \n '' \n '' \n error \n run_event_id     (10 fields, "\n"-joined)
```
* `run_event_id` = the event id of the run being recovered: the `event_id` that n8n stored in its task registry (`nora_task_events.event_id`, newest row of the task). It is a current-run event id (`ai.task.created` of the current run, or an `ai.task.decision` event of that run) and has the same format as an event id (`^[A-Za-z0-9._:-]{8,100}$`).
* Headers: `X-Awan-Timestamp`, `X-Awan-Callback-Version: 2`, `X-Awan-Run-Event-Id: <run_event_id>`, `X-Awan-Callback-Signature: v2=<64 hex>`. `X-Awan-Event-Id` must be absent/empty on a v2 request. Key, timestamp window (±300 s) and replay store are the same as v1.
* The version header only selects the verifier; the signed text starts with its own tag (`v2-callback`), so it cannot be downgraded: a v2 signature never verifies as v1 and the other way round, and the run id is never trusted unless it verified under the HMAC.
* v2 is valid only for the recovery shape. Every other callback (running, completed, needs_approval, failed with ids) stays v1 and is unchanged.
* In `optional` and `required` mode a recovery callback without a (valid) run id is refused: `401 missing_run_id` / `401 invalid_run_id`; unknown version → `401 unsupported_contract_version`; v2 on a non-recovery callback → `401 invalid_contract_version`; stale run → `409 stale_run` (no claim is kept, nothing changes). `off` mode and every other agent are untouched. An unsigned callback in `optional` mode is accepted as before (that is what `optional` means).
* Rollout: update the n8n recovery nodes (Find Stuck Tasks, Still Open, Sign Callback — Stuck Failed, Report Stuck Failed) **before** switching the mode from `off` to `optional`/`required`, otherwise the old v1 recovery callback is refused (the task then simply stays open until an administrator cancels or retries it).
