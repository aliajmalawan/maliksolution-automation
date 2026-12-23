# HMAC integration report — Inbox → n8n AI tasks (Nora)

Written 22 Dec 2026. Local branch `feature/n8n-task-hmac` (created from `main`, **nothing committed, nothing pushed**). Nothing was deployed; production, production `.env`, the production database, n8n and Meta/WhatsApp were not contacted; no Nora run, no Gateway credit, no real webhook request.

## 1. What was built

| Item | Where |
|---|---|
| Signing / verification class (`hash_hmac('sha256')`, `hash_equals`, timestamp ±300 s, format `^v1=[0-9a-f]{64}$`) | `app/Services/AiTaskSignature.php` (new) |
| `ai.task.created` and `ai.task.decision` are signed; headers `X-Awan-Timestamp`, `X-Awan-Task-Signature` | `app/Services/AiTaskCommandService.php` (`dispatchOne`, `notifyOne`) |
| Dedicated key `N8N_AI_TASKS_HMAC_KEY` (env only; ≥ 32 chars; must differ from `N8N_WEBHOOK_SECRET`); no key ⇒ nothing is sent, tasks wait (`not_configured`) | `AiTaskSignature::keyProblem()`, `AiTaskCommandService::config()` |
| `.env.example` documents the variable (empty) | `.env.example` |
| Test double verifies the HMAC like n8n; logs `hmac_ok` | `tests/mock_n8n.php` |
| 40 new checks (+ the key added to the 11 suites' test environments, + `DB_PORT` honoured in 8 suites' DSN, default unchanged 3306) | `tests/ai_task_commands.php` and the suites listed in §4 |
| PHP ↔ n8n compatibility test: the **real n8n node JavaScript** run on **real PHP requests** | `tests/n8n_hmac_compat.js`, fixture `tests/fixtures/n8n_task_hmac_nodes.json` |
| Guides | `HMAC_SETUP_GUIDE.md`, `HMAC_PRODUCTION_DEPLOYMENT.md` (this folder) |
| Release package (patch + checksums) | `C:\Users\MTS\releases\n8n-task-hmac\` |

Signing text (exactly as the n8n *Validate Event* node builds `sign_input`): `v1 \n timestamp \n event_id \n event_type \n external_id \n agent.slug \n routing.method \n decision \n report_url \n (instruction | note)`. The raw JSON body is **not** signed. The same `$ts` goes into the header and the signature; the signed values are read from the very array that is JSON-encoded and sent.

**Left unchanged on purpose:** WhatsApp/Meta signature checks, the Master Inbox→n8n events (`N8nService`), the shared-secret check of the callback `POST /api/n8n/agent-task` (n8n→Inbox; the optional callback HMAC added later is Part 2), retry/backoff/duplicate logic (same `event_id` per task run; each attempt gets a fresh timestamp and signature), and the existing `X-Awan-Signature` header on the task request. The last one is kept because the n8n *Task Webhook* node still authenticates with *Header Auth*; dropping it would make n8n refuse every task (HTTP 403). Whether to remove it later (set the webhook to no auth and rely on HMAC alone) is an owner decision with an n8n-side change.

## 2. Findings that matter

1. **Invalid HMAC ⇒ HTTP 400 ⇒ the Inbox marks the task Failed immediately** (4xx other than 408/425/429 is permanent by the existing design). A wrong key, a Crypto node on MD5, or a disabled Compute HMAC node fails every task. Prove the chain with one synthetic task in staging first.
2. **n8n draft (export 13:42): *Compute HMAC* is `disabled: true` and its parameters hold only `action: hmac`** — `type`/`encoding` are absent (Crypto defaults: MD5 / hex). *Verify HMAC* fails closed on anything but 64 hex characters, so this is safe but non-functional until the node is enabled and set to SHA256/HEX. Confirm in the UI (the export may simply omit values). I did not and cannot change n8n.
3. **Replay:** the signature stops tampering and forged tasks; a captured request stays valid for 300 s. Duplicate execution is prevented only by the n8n Data Table guard on `event_id` (best-effort, not atomic).
4. **Decision events** carry no `report_url`; n8n signs its constant `https://inbox.maliksolution.com/api/n8n/agent-task`. The Inbox signs `url('/api/n8n/agent-task')`, which equals that only when production `APP_URL` is `https://inbox.maliksolution.com` (preflight §2d checks this). Any other APP_URL would make decision signatures fail.
5. **Key hygiene:** read from the environment only, never stored in the DB or UI, never in messages (tests assert the key does not appear in configuration messages, n8n-double output or anything sent).

## 3. Master workflow `active: true` — live workflow or export discrepancy?

Evidence from the exports in `Downloads` (read-only inspection):

| Export | Nodes | `active` | `versionId` | Task Webhook |
|---|---|---|---|---|
| 10:45 (the live baseline) | 188 | true | `ce053c9b…` | none |
| 12:50 `(1)` | 188 | true | `ce053c9b…` (identical) | none |
| `(3)` 12:59 | 245 | true | `fe0e9fd5…` | disabled |
| `(5)` 13:41 | 245 | true | `5e91d750…` | disabled |
| `(6)` 13:42 | 245 | true | `1fb348df…` | disabled |

None of the files contains `activeVersionId`/`activeVersion`, so **the export format cannot tell a draft from a published version.** What it does show: the original 188-node Master *is* active (it is the live automation, `active: true` from the start), and the editor exports of the 245-node draft inherit that flag from the workflow, not from the draft's publication state. `versionId` changes on every save and, by itself, does not prove publication. Whether `fe0e9fd5…/5e91d750…/1fb348df…` were *published* cannot be determined from files — **only n8n's version history can say** (the entry marked *Published*). Practical consequence: if any of those versions *were* published, the task branch is still inert (Task Webhook, Report nodes, Compute HMAC, Recovery Schedule and the other branch triggers are disabled), but the unreviewed 57-node branch would be part of the live workflow. **Please check in n8n → Master → Version history which version is marked Published, and tell me.** I did not activate, deactivate, publish or save anything. No change is requested from me; if the published version turns out to be the 245-node one and you want it reverted to `ce053c9b…`, that is an n8n action that needs your approval.

## 4. Test results (throw-away MariaDB 10.4 on port 3317; the XAMPP server on 3306 and `awan_solutions` were not used)

| Suite | Result |
|---|---|
| `php -l` (AiTaskSignature, AiTaskCommandService, mock_n8n, ai_task_commands) | no syntax errors |
| `tests/ai_task_commands.php` (before my change: 185; now includes 40 new HMAC checks) | **225 passed, 0 failed** |
| `tests/n8n_hmac_compat.js` (real n8n node code on real PHP requests) | **23 passed, 0 failed** |
| `agent_health` / `csr_agent` / `n8n_settings` / `nora_inbox_contract` | 35 / 64 / 45 / 15 passed, 0 failed |
| `handover` / `handover_phase1` / `human_csr_team` | 41 / 100 / 60 passed, 0 failed |
| `rules_activation` / `rules_ai` / `rules_assistant` | 50 / 64 / 67 passed, 0 failed |
| `ai_employee_status` / `password_management` | 41 / 81 passed, 0 failed |
| `tests/master_task_branch.js` | 70 of 71: the 1 failure ("the 19 December export is refused as a base") is **environmental, not caused by this work**: the test looks for the old export at `Downloads\… (1).json`, which now holds the new live export, so nothing is refused. Not changed. |
| Suites not run | `acceptance`, `security_review`, `failure_handling`, `message_lifecycle` (they exercise WhatsApp/Meta paths, which this change does not touch; `acceptance.php`/`security_review.php` are also deleted in the production checkout) |

New HMAC checks (inside `tests/ai_task_commands.php`, group *HMAC signature*): valid signature; header format (`v1=` + 64 lowercase hex, 10-digit timestamp near now); the independent re-computation of the HMAC over the ten fields (multi-line/unicode/quotes in the instruction) equals what PHP sent; raw-body signature differs (proves "not the body"); verification of a valid request; altered event id, instruction, external id, agent, routing, decision, report URL, event type each ⇒ invalid; wrong timestamp (+1 s); wrong/zero signature; missing, prefix-less and upper-case signatures; missing/short timestamps; 301 s old and 301 s future-dated refused, 299 s accepted; wrong or no key; HTTP re-send of the captured request: untouched accepted, altered instruction / other event-id header / no signature / old timestamp rejected; retry after HTTP 500 keeps the event id and is re-signed and accepted; decision-event signing text and field extraction; configuration (no key ⇒ missing, short key ⇒ refused, same as shared secret ⇒ refused, long dedicated key ⇒ ok, messages never contain the key); cron without key sends nothing and marks `not_configured`; after the key is configured the waiting task is delivered by the next cron run; the key never appears in double output or traffic. Nora created and decision deliveries (real dispatch + real approval flow) accepted by the receiver check.

`tests/n8n_hmac_compat.js` (23 checks): the n8n nodes *Validate Event* and *Verify HMAC* — JavaScript copied unchanged from the export — accept the real PHP created and decision requests (11 signed fields; the instruction contains a newline) and refuse: altered instruction/task id/note/decision/routing, altered event id, header ≠ body event id, missing signature, changed timestamp, correctly signed 400 s-old request, a different key, MD5-length output.

Honest limits: (a) the n8n **Crypto node itself was not run** (no n8n access) — it is emulated with `createHmac('sha256').digest('hex')`; whether the real node is set to SHA256/HEX must be confirmed in the UI (§2.2). (b) The Validate Event code is patched in the test only at the Inbox origin (`https://inbox.maliksolution.com` → the local test origin); host rules are otherwise as exported. (c) Mutation check: swapping two signed fields in the class makes the suite fail (2 failures), so the checks are not vacuous.

## 5. Files changed (all uncommitted, branch `feature/n8n-task-hmac`)

Production code: `app/Services/AiTaskCommandService.php` (M), `app/Services/AiTaskSignature.php` (new), `.env.example` (M, documentation only).
Tests: `tests/ai_task_commands.php`, `tests/mock_n8n.php`, `tests/n8n_hmac_compat.js` (new), `tests/fixtures/n8n_task_hmac_nodes.json` (new), and the test environments / DSN port of `agent_health`, `csr_agent`, `handover`, `handover_phase1`, `human_csr_team`, `n8n_settings`, `nora_inbox_contract`, `rules_activation`, `rules_ai`, `rules_assistant`, `ai_employee_status` (DSN port only).
Docs: `docs/n8n/HMAC_INTEGRATION_REPORT.md`, `HMAC_SETUP_GUIDE.md`, `HMAC_PRODUCTION_DEPLOYMENT.md`.
Earlier uncommitted work on this machine (task-branch builder, verifier, docs, `.gitignore`) is untouched. `C:\Users\MTS\releases\n8n-task-hmac\`: `01-hmac-code.patch` (Part 1 only, outbound), `02-callback-hmac-cumulative.patch` (Part 1 + Part 2, the one to approve), `CHECKSUMS.txt`. The patch applies cleanly (`git apply --check`) to a clean export of production commit `cd8f566`; `php -l` passes there.

## 6. Risks and unresolved

1. Compute HMAC disabled / possibly MD5 in the draft (§2.2) — unverified in n8n.
2. HTTP 400 ⇒ permanent failure (§2.1) — consider (owner decision, not done) retrying `400 invalid signature` a few times, or alerting, so a mis-set key does not burn tasks.
3. Replay window 300 s; best-effort duplicate guard.
4. APP_URL must be exactly `https://inbox.maliksolution.com` for decision signatures.
5. Published-vs-draft state of the Master unknown (§3).
6. Error workflow `B5rO9oB82bkE5He8`, execution-data retention (may store headers) and the other gates G1–G9 remain open (`MASTER_TASK_BRANCH_DEPLOYMENT.md`).
7. Production has uncommitted local changes (`.htaccess`, `config/database.php`); the patch does not touch them, but the later merge/deploy of `main` must account for the patched `AiTaskCommandService.php`.

## 7. Approval needed before production

Only this, and nothing more: *apply `02-callback-hmac-cumulative.patch` (sha256 in `CHECKSUMS.txt`; supersedes the outbound-only `01-hmac-code.patch`) to the production checkout, steps §2–§4, §6–§7 of `HMAC_PRODUCTION_DEPLOYMENT.md`, no URL, no key, callback mode left unset (`off`), no migration, no n8n changes.* The key (§5), migration 039 and the callback mode (§11), `N8N_AI_TASKS_WEBHOOK_URL`, n8n publish/enable and the first real task are separate approvals.

---

# Part 2 — callback direction (n8n → Inbox), implemented locally 22 Dec 2026

Contract, modes, migration and rollout: **`HMAC_CALLBACK_CONTRACT.md`**. Nothing deployed; no n8n workflow, credential, production `.env`, production DB or Git was touched.

## Changed / new files (all uncommitted, branch `feature/n8n-task-hmac`)

| File | Change |
|---|---|
| `app/Services/AiTaskCallbackAuth.php` | new: mode, applicability (nora-ai-csr + action task only), gate, atomic replay claim/release |
| `app/Services/AiTaskSignature.php` | callback section: signing text (9 fields, tag `v1-callback`), sign/verify, allowed keys per status |
| `app/Controllers/N8nController.php` | `agentTask()` only: gate before `handleApi`, claim released on 5xx/exception (1 line replaced, 8 added) |
| `database/migrations/039_n8n_callback_replays.php` + `database/rollback/039_n8n_callback_replays_down.sql` | new table `n8n_callback_replays` (hash of signature, 10-minute retention) and its rollback |
| `.env.example` | `N8N_AI_TASKS_CALLBACK_HMAC=off` (documented) |
| `tests/ai_task_commands.php` | 109 new checks (group *Callback HMAC*, incl. the event-id rule); scope guard allows migration 039 |
| `tests/n8n_callback_sign.js` | new: the four n8n Code-node bodies + emulated Crypto node (independent signer for PHP to verify) |
| `tests/n8n_guard.php` | `protected_changed()` accepts only the exact approved N8nController hook: the single `handleApi` line replaced by the 9 pinned lines directly after the `authenticatedJson('api/n8n/agent-task')` anchor; any other difference is refused. `tests/n8n_guard_selftest.php` (new, 24 checks) proves that unrelated or extra changes are rejected |
| `tests/ai_employee_status.php`, `tests/support_agents.php` | migration-039 allowance / DSN honours `DB_PORT` (default 3306) |
| `docs/n8n/HMAC_CALLBACK_CONTRACT.md` (new), `HMAC_PRODUCTION_DEPLOYMENT.md` (§11), this report | docs |
| release package `C:\Users\MTS\releases\n8n-task-hmac\02-callback-hmac-cumulative.patch` + `CHECKSUMS.txt` | full diff against production commit `cd8f566` (replaces 01; apply one, not both); `git apply --check`, apply and `php -l` verified on a clean export of `cd8f566` |

## Migration requirements
039 is needed only before `optional`/`required`. Additive `CREATE TABLE IF NOT EXISTS`; rollback = `DROP TABLE` + delete the `migrations` row (after setting the mode to `off`). Not run against any real database; tested on the throw-away DB (it is applied by the suite's own `migrate.php` run there).

## Tests (throw-away MariaDB on port 3317, then shut down)
| Suite | Result |
|---|---|
| `ai_task_commands` (includes Phase 1 HMAC group and the callback group) | **334 passed, 0 failed** (225 before Phase 2) |
| `n8n_hmac_compat.js` (Inbox → n8n, real n8n node code) | 23 passed |
| `agent_health` 35, `csr_agent` 64, `n8n_settings` 45, `nora_inbox_contract` 15, `handover` 41, `handover_phase1` 100, `human_csr_team` 60, `rules_activation` 50, `rules_ai` 64, `rules_assistant` 67, `ai_employee_status` 41, `support_agents` 67, `password_management` 81 | all 0 failed |
| `master_task_branch.js` | 70 of 71 — the one failure is the environmental "19 December export" check described in Part 1 (unrelated) |

What the 109 callback checks cover (event-id rule: every status with an empty/missing id is `401 invalid_event_id` on `optional` and `required`, via signed-empty and empty-header variants, no replay row consumed; only the recovery callback — `failed` without/with-empty `execution_id` and `workflow_id` — is accepted without one): signing text written out by hand for running and recovery-failed (empty fields kept); JavaScript-built (independent of PHP) running, completed, needs_approval, failed and recovery-failed callbacks accepted in `optional` and `required`; modes (off ignores everything; optional accepts unsigned; required refuses unsigned, also with a differently spelled/padded slug; a typo mode = required; missing key = 503); tampering with output, status, external_id, execution_id, workflow_id, agent, event id (altered and removed), timestamp, signature; malformed/empty/upper-case signature, short/missing timestamp, malformed event id; 301 s old and 301 s future requests refused, 290 s accepted; unsigned extra fields (`title`, `progress`, `output`, `parent`, `action`, `conversation_id`, `kind`), non-string values and an out-of-contract status refused after a valid signature; empty signing fields; the shared secret still required; **duplicates**: second identical request → 200 `duplicate:true`, stored output and event count unchanged, recognised by another app instance, 9-minute-old claim still blocks, 11-minute-old claim purged; only a hash is stored; rejected requests never consume a claim; claim released by a 5xx and kept by a 200; **12 parallel PHP processes → exactly 1 winner**; replay table missing → 503 (fail closed) and recovery once it is back; Hira, other agents, heartbeat, health, log, get, `/api/n8n/reply`, `/api/n8n/action` unaffected in `required` mode; no key, signature or output in server output, app logs, API logs, events, the replay store or error responses.
Mutation check: removing the duplicate check, the shape check, the signature comparison, or making the gate apply to every agent each makes the suite fail (5 / 9 / 11 / 9 failures); files were restored byte-identical afterwards.

## Limits and remaining risks
1. **The real n8n Crypto node, the HTTP node with Header Auth + custom headers and an n8n-side Code node have not been run** (no n8n access): the n8n nodes in the contract are a specification, signed here by an equivalent JavaScript with `node:crypto`.
2. **Concurrency**: the HTTP-level test server (`php -S`) is single-threaded; true concurrency was tested at the database claim (12 OS processes), which is where atomicity lives. A production PHP-FPM race goes through the same `INSERT` on the primary key.
3. **Order of rollout is critical**: `required` before the four Report nodes sign ⇒ every Nora callback 401 ⇒ n8n's classifier treats it as permanent ⇒ tasks end *failed*. The default `off` and the `optional` phase exist for this reason.
4. A callback whose processing returned 4xx (e.g. 409 `approval_pending`) keeps its claim, so an identical retry answers `duplicate`; n8n re-signs each retry (new timestamp), so this is theoretical.
5. Clock skew > 300 s between n8n Cloud and the production server rejects all signed callbacks.
6. `N8nController.php` is a protected file in the test guards; the guard now accepts exactly this hook. Please review that single change deliberately.
7. Everything in Part 1 remains open (Compute HMAC disabled/MD5 in the draft, published-version question, HTTP 400 ⇒ Failed, replay window for Inbox→n8n).
8. Throw-away resources used (DB server on 3317, extra test servers on 8341–8344) were shut down; scratch folders removed.
