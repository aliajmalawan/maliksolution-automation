# Coordinated agent routing — reconciliation and proposal (Phase 5)

Status: **proposal only. Nothing in the routing was changed.** The recommended flow needs edits to protected files, so it waits for approval.

## 1. What happens today (read from the code)

```
WhatsApp webhook → WebhookService → ConversationService::receive…
   transaction:  store message + media + counters
                 N8nService::enqueueInbound($mid)      queues message.received ONLY if the number's mode is "ai"
   after commit: AutomationService::onInbound(...)     runs ONLY if the number's mode is "rules" (and automation is on)
```

* A number has exactly one mode: `off`, `ai` (n8n Master AI Automation answers) or `rules` (Rules Assistant answers). The two never run on the same number.
* `N8nService::aiAllowed()` is the single AI gate (queue, delivery and reply acceptance): mode must be `ai`, the AI master switch on, channel active, conversation not paused. Human takeover = `pauseAi()`; being assigned is routing, not takeover.
* Duplicate protection already in place: `message.received` event id is derived from the WhatsApp message id (a re-delivered webhook cannot queue twice); `messages.wamid` is unique; `rules_log` UNIQUE (message_id, rule_key) (Phase 3).
* Which n8n sub-workflow (CSR / Sales / Hira) answers is decided **inside the Master workflow in n8n**. No export of it is in the repository, so that part is **not verified**.

## 2. Recommended flow against the existing system

| Step | Status |
|---|---|
| Validate and store the message | exists |
| Check AI pause / human takeover | exists (`aiAllowed`, `pauseAi`) |
| Matching enabled rule → Rules Assistant | exists (Phase 3), on `rules` numbers only |
| No match → CSR Agent | **missing**: a `rules` number never reaches n8n (needs the change in §3) |
| Simple query → CSR, complex → Hira | **cannot be done in PHP.** Hira is a human handover module (not an AI), and the simple/complex decision is made in the Master workflow. Hira's own branch is uncommitted |
| Human required → assign agent and pause AI | exists: CSR `escalate` action pauses the AI and notes the chat; auto-assign exists |
| Agent unavailable → human queue | exists: when the AI is off, paused, inactive or n8n is down, nothing is queued and the chat stays in the inbox |

## 3. Change that needs approval (protected file `app/Services/N8nService.php`)

Add a fourth number mode `rules_ai` ("Rules first, then CSR Agent"). Exact edits:

1. line 21 `MODES` += `'rules_ai'`.
2. line 176 `aiAllowed()`: accept `ai` **and** `rules_ai`.
3. `enqueueInbound()` (called inside the storing transaction): return immediately for `rules_ai`.
4. new `enqueueAfterNoMatch(int $messageId)`: same body as `enqueueInbound` for a `rules_ai` number; deterministic event id (unchanged formula), so it cannot queue twice.
5. lines 195, 228, 249 (`aiState`, `enqueueLead`, `enqueueAgentMessage`): treat `rules_ai` like `ai`.
6. line 403 (n8n status text): count `rules_ai` numbers.

`ConversationService`, the webhooks, `/api/n8n/reply`, `n8n_outbox` and the Master workflow need **no** change. In `AutomationService` (not protected), for a `rules_ai` number: run the rules; a match answers and **nothing** is queued; no match (`no_match` already logged) calls `enqueueAfterNoMatch`. A rule that matched but failed to send is **not** sent to the AI (a human sees it), so two agents can never both answer one message.

Never-two-agents guarantee: one decision row per message (`rules_log` unique key), the AI event id is derived from the message id, and the AI is queued only from the no-match branch.

Also needed on the n8n side (not done, needs the owner): the Master workflow must keep working unchanged for events it already receives; only *when* `message.received` arrives changes.

## 4. Not implemented, and why

* Simple/complex split to CSR/Hira: no Hira workflow exists; deciding complexity belongs in the existing Master workflow.
* A conversation-level DB lock was not added: the unique keys above already make each step atomic. Say so if you want an additional `GET_LOCK` around rule handling.

## Implemented: `rules_ai` mode (approved)

A WhatsApp number can now be in `rules_ai`: the Rules Assistant answers first, and only a text message that no rule (or built-in welcome/away message) answered is queued for the CSR Agent.

- **Migration 035** widens `whatsapp_channels.automation_mode` to `off | ai | rules | rules_ai` (no row changes). Rollback: `database/rollback/035_rules_ai_mode_down.sql` (rules_ai numbers become `rules`). Apply it before assigning a number as "Rules, then CSR Agent".
- **`N8nService.php` (six replaced lines, the rest additions):** `MODES` + `AI_MODES`; `aiAllowed()` and `aiState()`, `enqueueLead()`, `enqueueAgentMessage()` accept both AI modes; `enqueueInbound()` returns early for `rules_ai`; new `enqueueAfterNoMatch()` (returns null when queued, otherwise the reason) sharing the same deterministic event id; status text counts `rules_ai`. `pauseAi`, `resumeAi`, `processReply`, `deliver` are untouched.
- **Order for one inbound message:** takeover / AI pause (silent for both) → Rules agent on? (if off, the CSR Agent gets the message) → welcome/away and rules by priority → if nothing answered, `RulesAssistantService::routeToCsr()`.
- **Exactly once:** `routeToCsr()` refuses when `rules_log` already holds a `replied`, `pending` or `failed` row or a built-in reply for that message, claims `route:csr` (unique per message) before queueing, and the n8n event id is derived from the WhatsApp message id. If the rules engine throws, the message still reaches the CSR Agent unless something was already claimed.
- **Failure of the CSR side** (n8n not configured, AI auto-reply off, paused, enqueue error) is logged as `csr_not_sent` with the reason; nothing is sent and the chat stays for a human.
- **Known limit:** a built-in welcome/away message is logged after it is sent; a crash between those two steps could allow a second (CSR) answer. Not live-verified with a real n8n: tests only prove the event is queued in `n8n_outbox`.
