# Customer Support — activation readiness checklist

Branch `feature/support-inbox` (uncommitted at the time of writing). Written 2026-12-17.

**Status words used below**

| Word | Meaning |
|---|---|
| **VERIFIED (local)** | Proven by an automated test against a throw-away database, a local copy of the app and a test double of Meta / n8n. Nothing real was contacted. |
| **NOT VERIFIED** | Could not be checked from here (production, real Meta, real n8n, real phone). Needs the steps in the "How to verify" column, done by the owner or with the owner's approval. |
| **BLOCKED** | Missing code or a decision the owner has not made. |

> **Production is NOT activated and nothing here claims it is.** No real end-to-end run (a real phone → real Meta → this server → real n8n → a reply back to the phone) has been done. That run is the last item of this checklist and only the owner can authorise it.

---

## 1. Summary

| # | Area | Status |
|---|---|---|
| 1 | Database | Local migrations VERIFIED · production **NOT VERIFIED** |
| 2 | PHP application | VERIFIED (local) · server settings **NOT VERIFIED** |
| 3 | Webhook endpoint | Logic VERIFIED (local) · public URL / Meta subscription **NOT VERIFIED** |
| 4 | WhatsApp number configuration | Isolation VERIFIED (local, test double) · real numbers **NOT VERIFIED** |
| 5 | n8n workflow connection | PHP side VERIFIED (local, test double) · live workflow **NOT VERIFIED**, workflow contents **not inspected** |
| 6 | Agent assignments | VERIFIED (local) |
| 7 | Hira CSR | **BLOCKED** — not in `main`; only an uncommitted mock scaffold exists |
| 8 | Human handover | PHP side VERIFIED (local) · Hira handover **BLOCKED** · Gmail notification **NOT FOUND** in this code |
| 9 | Logs and error monitoring | Logging VERIFIED (local) · alerting / rotation **BLOCKED** (not built) |
| 10 | Background jobs / cron | Behaviour VERIFIED (local) · scheduling on the server **NOT VERIFIED** |
| 11 | Test results | See section 12 — one known failure (test 46) |
| 12 | Real end-to-end test | **NOT DONE** |

---

## 2. Database

| Check | Status | How to verify / do |
|---|---|---|
| Migrations 001–020 apply cleanly to an empty database | VERIFIED (local) — every suite builds a fresh DB with `php database/migrate.php` | — |
| This branch adds **no** migration | VERIFIED — the Support work uses existing tables only | — |
| Production database is at migration 020 | **NOT VERIFIED** (production DB was never contacted) | On the server: back up first, then `php database/migrate.php` (owner runs it; it is idempotent) and confirm the Health check page is green |
| Backup taken before any migration | **NOT VERIFIED** | Owner: full dump + copy of `storage/` and `.env` |
| `main` test 46 (Command Center) needs table `ai_task_commands` but `main` has no migration for it (migration `021_ai_commands` lives on another branch) | **BLOCKED** — owner decision on which branch owns migration 021 (or use ≥027 for new ones) | Decide before merging; do not merge the other branch's 021 blindly |
| Optional fixes that need a new migration (outbound `client_token` duplicate-send guard; per-number contact notes) | **BLOCKED** — not approved, not written | Use a number ≥027 to avoid clashing with 021–026 elsewhere |

## 3. PHP application

| Check | Status | How to verify / do |
|---|---|---|
| PHP 8.2, extensions curl, mbstring, pdo_mysql, openssl, fileinfo | **NOT VERIFIED** on the server | Health check page (System Settings) |
| `.env` complete (names only): `APP_URL APP_KEY APP_DEBUG=false DB_* META_APP_ID META_APP_SECRET META_GRAPH_API_VERSION WEBHOOK_VERIFY_TOKEN APP_TIMEZONE TRUSTED_PROXIES FORCE_HTTPS` and, for n8n, `N8N_WEBHOOK_URL N8N_WEBHOOK_SECRET` | **NOT VERIFIED** (production `.env` was never read, by design) | Owner checks each is set; never paste values into chat |
| `APP_KEY` is set, is the **same** key that encrypted the stored WhatsApp tokens, and is backed up | **NOT VERIFIED** | Losing it makes every stored token undecryptable |
| `APP_DEBUG=false`, HTTPS enforced, `TRUSTED_PROXIES` correct for the host | **NOT VERIFIED** (local tests ran over HTTP) | Open the site over HTTPS; the session cookie must show `Secure` |
| `storage/` writable, `.env` is mode 600, `/.env` `/storage/…` `/app/…` `/database/schema.sql` are not downloadable | **NOT VERIFIED** | Health check does real HTTP requests for these |
| Security review (SQL injection, XSS, CSRF, sessions, authorization, webhook / API auth, uploads, secret exposure) | VERIFIED (local) — `tests/security_review.php`, 62 checks | — |
| Known hardening gaps, not fixed: no `script-src` in the CSP; outbound send has no duplicate guard | **BLOCKED** (need approval) | See section 13 |
| Code deployed | **NOT DONE** — nothing was committed, pushed or deployed | Needs the owner's approval for commit and deploy |

## 4. Webhook endpoint

| Check | Status | How to verify / do |
|---|---|---|
| Verification handshake (right / wrong verify token) | VERIFIED (local) | — |
| `X-Hub-Signature-256` required; empty / wrong / malformed refused; nothing stored on refusal | VERIFIED (local) | — |
| Raw payload stored before processing; duplicate bodies and duplicate message ids create one message; worker retries once, never twice | VERIFIED (local) — lifecycle, failure_handling, security_review, acceptance 14 | — |
| Unknown `phone_number_id` is acknowledged and ignored | VERIFIED (local) | — |
| Public HTTPS URL `https://<host>/webhooks/whatsapp.php` reachable from the internet | **NOT VERIFIED** | Meta dashboard → Webhooks → "Verify and save" |
| Meta app subscribed to the `messages` field for each WABA | **NOT VERIFIED** | Meta dashboard |
| `META_APP_SECRET` in `.env` equals the real app secret | **NOT VERIFIED** | A real signed test delivery from Meta must be accepted (200) and appear in Logs → Webhooks |

## 5. WhatsApp number configuration

| Check | Status | How to verify / do |
|---|---|---|
| Each number has its own Phone Number ID, WABA ID and encrypted token; tokens never shown (last 4 characters only); reveal endpoints Super-Admin only | VERIFIED (local) | — |
| A reply leaves through the number its conversation belongs to, with that number's token; a wrong token yields a visible "failed" message | VERIFIED (local, against a test double that enforces token ↔ number) | — |
| Number isolation: one campus's agent cannot list, open, search, send into, fetch media of, or see counts for another number | VERIFIED (local) | — |
| Real numbers added in **Channels**, tokens valid, display names approved | **NOT VERIFIED** | Channels page → test each connection; send a template to **your own** phone |
| Each channel's mode is deliberate: **AI (n8n)** only on the number(s) meant to run the AI; others stay on their current mode | **NOT VERIFIED** | Channels page |
| Known behaviour, not a bug: the same customer on two numbers is one contact with two conversations; `contacts.notes`, name and e-mail are shared | Documented — change **BLOCKED** | See section 13 |

## 6. n8n workflow connection

| Check | Status | How to verify / do |
|---|---|---|
| Event contract (`message.received`, `message.sent_by_agent`, `lead.created`), outbox retries (same event id and body), skip after takeover, permanent 4xx, eight attempts then failed | VERIFIED (local, test double) | — |
| `/api/n8n/reply`: Header Auth, `reply_id` idempotency, identifier coherence, 409 on pause / mode / human, 24-hour window | VERIFIED (local) | — |
| `/api/n8n/action` `escalate` hands a chat to a human (AI pauses, note, follow-up flag) | VERIFIED (local) | — |
| The n8n webhook URL is the **Production** URL, the Header Auth secret matches `N8N_WEBHOOK_SECRET`, the workflow is **active** | **NOT VERIFIED** | Dashboard / System Settings "n8n connection" card; then the real end-to-end test |
| Workflow internals (Master AI, Workflow A, Workflow B, department / CSR / Sales / technical routing, Gmail node) | **NOT INSPECTED** — the workflow JSON is not in the repository and live n8n was not called | Provide a sanitised export (no credentials) to review it |
| Department routing | **NOT FOUND in PHP** — events carry `channel_id`, phone, memory key, message and (for leads) a `lead` object, but no department. Any routing happens inside n8n | Confirm in the workflow |
| Only **text** messages are forwarded to n8n (voice, image, document are not) | Documented | Decide whether the AI should see them |

## 7. Agent assignments

| Check | Status |
|---|---|
| Assign, transfer, unassign, "Take chat" (atomic: the second claimant gets a clear refusal), assignment history, team workload | VERIFIED (local) — `tests/support_agents.php`, 67 checks |
| Only agents with access to the number can be assigned; an agent cannot assign others | VERIFIED (local) |
| Assigning does **not** pause the AI (only Take over or an agent's own reply does) | VERIFIED (local) — acceptance 30 |
| EduPortal hand-over can no longer touch a chat outside the caller's scope (bug fixed on this branch) | VERIFIED (local) |
| Real agents created with the right role and number access | **NOT VERIFIED** — Agents page |
| Dashboard numbers (total / open / pending / resolved / unassigned / unread / failed / first response, per agent) are scoped and live | VERIFIED (local) — `tests/support_dashboard.php`, 24 checks |

## 8. Hira CSR

**BLOCKED.** `main` contains no Hira code. A scaffold exists only in the `maliksolution-hira` worktree, uncommitted, with a mock notifier. It passed its own 15 tests (69 checks) in an isolated copy, but it is not deployed, not merged and not connected to anything real. Do not describe Hira as active.

Open items for Hira (owner decisions): whether to commit and merge that branch; how its handover should assign an agent (assign-then-pause is the documented order); what notifies a human (Gmail node?).

## 9. Human handover

| Check | Status |
|---|---|
| Agent "Take over" and an agent's own reply pause the AI; "Resume AI" releases it; the AI never replies to a paused chat; queued n8n events are skipped after takeover | VERIFIED (local) — acceptance 24, 30, 31 |
| n8n `escalate` action | VERIFIED (local) |
| Customer asking for a person (EduPortal leads) pauses the AI and cancels scheduled follow-ups | VERIFIED (local) — acceptance 39 |
| **Known gaps (fixes written about, not made):** a reply typed on the WhatsApp Business **phone** does not pause the AI; the pause after an agent reply is applied just after the send (about one second of overlap); "Resume AI" ignores *why* it was paused | OPEN — need approval (they touch protected pause/resume behaviour) |
| `escalate` does not assign an agent or notify anyone (it flags the chat for follow-up) | Documented |
| **Gmail notification** | **NOT FOUND** — there is no Gmail code in this repository. If it exists it lives in n8n and was not inspected |

## 10. Logs and error monitoring

| Check | Status | How to verify / do |
|---|---|---|
| Application errors go to `storage/logs/app-YYYY-MM-DD.log` with secrets redacted; none of the tested secrets appeared in any log | VERIFIED (local) | — |
| In-app logs: Logs → Webhooks, API, Audit; failed webhooks can be retried from there | VERIFIED (local) | — |
| Failed outgoing messages are kept with a reason and counted on the dashboard | VERIFIED (local) | — |
| Log files are **not rotated or deleted** (only API / audit table rows are pruned by `log_retention_days`) | **BLOCKED** — add rotation on the server or a code change | Set up `logrotate` / a cPanel cleanup |
| **No alerting** (nobody is told when the worker stops, n8n is down, or failures spike) | **BLOCKED** — not built | Add an external uptime monitor on `/login` and a check on the cron heartbeat |

## 11. Background jobs and cron

| Job | Schedule | Status |
|---|---|---|
| `php cron/process_webhooks.php` | **every minute** | Behaviour VERIFIED (local): overlapping runs are prevented by a lock file and atomic claims; temporary failures retry with growing delays; permanent failures kept for manual retry; n8n outbox is dispatched here too. **Scheduling on the server NOT VERIFIED** |
| `php cron/maintenance.php` | **hourly** | Behaviour VERIFIED (local): auto-close of idle chats (if set), log pruning, interrupted sends turned into "failed". **Scheduling on the server NOT VERIFIED** |

How to verify on the server: add both entries (see `docs/INSTALL.md` §8), wait two minutes, then open System Settings → Health check; the "queue worker" age must be under about two minutes.
Without the every-minute job, incoming messages arrive late and n8n events are not retried.

## 12. Test results (2026-12-17, local, throw-away databases, no real service contacted)

| Suite | Result |
|---|---|
| `tests/acceptance.php` | **51 of 52 tests, 742 checks.** Test 46 fails (3 checks, "Command Center") because `main` references table `ai_task_commands` but has no migration for it. It fails identically on a pristine copy of `main`. |
| `tests/support_agents.php` | 67 / 67 |
| `tests/message_lifecycle.php` | 41 / 41 |
| `tests/support_dashboard.php` | 24 / 24 |
| `tests/security_review.php` | 62 / 62 |
| `tests/failure_handling.php` | 16 / 16 |

Acceptance tests 4, 9, 10 and 13 are marked **manual follow-up** in `docs/ACCEPTANCE.md`: they need real Meta and a real phone. They have **not** been done.

Run any suite with `APP_ENV=testing DB_NAME=<name>_test php tests/<file>.php` — each refuses to run against a non-test database or a non-local host.

## 13. Owner decisions that block or shape activation

1. Approve **commit / merge** of `feature/support-inbox` (and decide how it relates to the desktop-api and Hira branches).
2. Decide the **migration number** for anything new (≥027) and which branch owns `021_ai_commands` (fixes test 46).
3. Approve or decline: outbound **duplicate-send guard** (`client_token`); **per-number contact notes**; the three **AI pause/resume** fixes in section 9; adding **`script-src` to the CSP**; log rotation and alerting.
4. Provide a **sanitised export of the n8n workflows** (Master AI, A, B, Hira) if routing / Gmail / handover inside n8n should be reviewed.
5. Decide whether **Hira** becomes part of `main`.

## 14. Go-live sequence (only after the items above are decided and the owner approves each step)

1. Back up database, `storage/`, `.env`, and the current code.
2. Deploy the approved code to a **staging copy first**, pointing at a **test WhatsApp number**.
3. Apply migrations on staging; Health check green.
4. Add the two cron jobs; confirm the worker heartbeat.
5. Meta: verify the webhook URL with the staging verify token; subscribe `messages`.
6. Send a message **from your own phone** to the test number → it appears in the inbox on the right number only.
7. Reply from the inbox → arrives on your phone from the same number; delivered / read ticks update.
8. Switch only the test number to **AI (n8n)**; send a message; confirm the AI reply, then Take over (AI stops), then Resume.
9. If Hira / Gmail handover is in scope, repeat with a handover request and confirm the human is notified.
10. Two agents on two numbers: confirm neither sees the other's chats.
11. Review logs; confirm no secret appears and no unexpected failures.
12. Only then repeat on production, one number at a time, with the previous version and database backup ready to restore.

**Rollback:** restore the previous code; restore the database backup if a migration was applied (down scripts are in `database/rollback/`); switch the channel back to its previous mode in Channels.

Until step 6–8 have been done by a person with a real phone, this system is **ready for staging, not verified for production.**
