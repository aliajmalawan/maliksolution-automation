# HMAC setup guide — Inbox → n8n AI-task webhook

Status: **prepared locally, nothing deployed, nothing changed in n8n or on production.** Read `HMAC_INTEGRATION_REPORT.md` first for what was built and tested.

## 1. The contract (must match n8n exactly)

| Item | Value |
|---|---|
| Header | `X-Awan-Task-Signature: v1=<64 lowercase hex>` |
| Timestamp header | `X-Awan-Timestamp: <10-digit Unix time>` (n8n accepts ±300 s) |
| Algorithm / encoding | HMAC-SHA256, HEX (n8n node *Nora · Task · Compute HMAC*, Crypto node) |
| Key | `N8N_AI_TASKS_HMAC_KEY` (Inbox `.env`) = secret of the n8n credential **Crypto account 2** |
| Signed text | the ten fields below joined with `\n` — **not** the raw JSON body |

```
1  v1
2  X-Awan-Timestamp
3  event_id                (header X-Awan-Event-Id = body.event_id)
4  event_type              ai.task.created | ai.task.decision
5  task.external_id
6  agent.slug
7  routing.method          '' for decisions
8  decision                '' for created events
9  report_url              created: body.report.url   decision: the fixed Inbox callback https://inbox.maliksolution.com/api/n8n/agent-task
10 instruction (created)   or   note (decision)       ← free text is last so fields cannot shift
```
Empty values stay empty strings (the separator is still written). Implementation: `app/Services/AiTaskSignature.php`.

Two headers are sent together on purpose:

* `X-Awan-Signature` — the existing shared secret (`N8N_WEBHOOK_SECRET`). The n8n **Task Webhook** node still uses *Header Auth* (`Header Auth account`), so it keeps working. It is **not** the HMAC key. (Nora AI's own webhook uses `X-Awan-Delivery-Token` instead: `docs/NORA_AI_TASKS.md` §3.)
* `X-Awan-Task-Signature` + `X-Awan-Timestamp` — the new HMAC, checked by the nodes behind the webhook.

The callback Inbox ← n8n (`POST /api/n8n/agent-task`) always requires the `X-Awan-Signature` shared secret. For the agent `nora-ai-csr` it can additionally require an HMAC signature (`X-Awan-Callback-Signature`, `X-Awan-Timestamp`, `X-Awan-Event-Id`) with replay protection, controlled by `N8N_AI_TASKS_CALLBACK_HMAC=off|optional|required` (default `off` = behaviour as before). The exact contract, the four n8n Code nodes and the rollout order (off → optional → required, migration 039 before `optional`) are in `HMAC_CALLBACK_CONTRACT.md`; deployment is in `HMAC_PRODUCTION_DEPLOYMENT.md` (§4 and §11). WhatsApp/Meta webhooks and the Master Inbox webhook are untouched.

## 2. The key

Rules: ≥ 32 characters, random, **different from `N8N_WEBHOOK_SECRET`**, stored only in (a) the Inbox `.env` on the server and (b) the n8n credential *Crypto account 2*. The Inbox refuses to send (tasks wait as *not configured*, nothing goes out unsigned) when the key is missing, shorter than 32 characters or equal to `N8N_WEBHOOK_SECRET`. The key is read from the environment only; it is not stored in the database and not shown in any page.

Do **not** paste the key into chat, tickets, screenshots, shell history or git. Suggested way to get one without it ever being displayed in a shared place:

1. On your own PC, in a password manager, generate 64 hex characters (or run `php -r "echo bin2hex(random_bytes(32));"` in a private terminal and copy it straight into the password manager; close the terminal).
2. n8n → Credentials → **Crypto account 2** → paste the value into the secret field → Save. (Credential is shared with the owner account; do not make a copy of it with another value.)
3. Server `.env`: use the hidden-input method in `HMAC_PRODUCTION_DEPLOYMENT.md` §5 (it never echoes the key).

## 3. n8n draft — three things to confirm in the UI (not changed by this work)

The latest export (`Master AI Automation (6).json`, 245 nodes) shows, and the Inbox cannot fix from its side:

1. **Compute HMAC is disabled.** A disabled Crypto node passes the data through with no `hmac`; *Verify HMAC* then refuses everything (fails closed). It must be enabled before testing.
2. **Compute HMAC parameters contain only `action: hmac`.** `type` and `encoding` are missing from the export; n8n's Crypto defaults are *MD5* / *hex*. MD5 gives 32 hex characters and *Verify HMAC* requires 64. Open the node and check it reads **Type: SHA256**, **Encoding: HEX**, **Credential: Crypto account 2**, **Value: `{{ $json.sign_input || 'invalid' }}`**, property name `hmac`. (If the UI already shows SHA256 the export simply omitted it — please confirm by looking, not by assuming.)
3. The webhook, the three Report nodes, Recovery Schedule, Check Task Status and Report Stuck Failed are disabled in the export. Keep them disabled until the staging/production gates in `MASTER_TASK_BRANCH_DEPLOYMENT.md` are met.

## 4. Local verification (no n8n, no production)

Throw-away database only (see the report for the exact commands):

```
php -l app/Services/AiTaskSignature.php app/Services/AiTaskCommandService.php
php tests/ai_task_commands.php                 # includes the HMAC group (valid/invalid/tamper/expiry/retry/decision/config)
HMAC_CAPTURE_FILE=<file> php tests/ai_task_commands.php
node tests/n8n_hmac_compat.js <file>           # runs the real n8n node code on real PHP requests
```

## 5. What this does NOT protect against

* **Replay inside the 300-second window.** A captured request can be re-sent for 5 minutes. n8n's Data Table duplicate guard (`nora_task_events`, keyed by `event_id`) is what stops a duplicate run, and it is best-effort, not atomic. The signature only guarantees nobody can change or invent a task.
* The signature does not hide the content (TLS does that). Execution history in n8n stores request headers/bodies: check that the *Crypto account 2* secret and `X-Awan-*` headers are acceptable there (gate G2 in the Master task-branch document).
* A leaked key allows forged tasks until it is rotated (see rollback/rotation in `HMAC_PRODUCTION_DEPLOYMENT.md`).
