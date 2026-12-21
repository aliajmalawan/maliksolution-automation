# Human handover (Phase 7)

When the AI cannot resolve a case it passes the conversation to the support team. The pause/resume services are **not changed**:
`N8nService::pauseAi()` / `resumeAi()` and `ConversationService::assign()` are only *called*. `ChatController::resumeAi` received one reviewed authorization guard (see HUMAN_HANDOVER_PHASE1.md).

## Flow

```
n8n (Master AI / CSR Agent) calls  POST /api/n8n/action  action=escalate
      params: conversation_id, reason, reason_code, summary           (the last three are optional, additive)
 1. N8nService::pauseAi(conv,'ai_escalated')            existing: the AI stops answering this chat
 2. internal note + follow-up flag + realtime inbox event   existing
 3. HandoverService::record()                            NEW: one record per open case
      - reason code (allow-list), reason text, concise summary (the AI's own, else built from the chat; secrets masked)
      - assign: chat already has an agent -> kept; else an ONLINE agent with access to the number and the fewest open chats
                (confirmed by reading the assignment back); nobody online or automatic assignment off -> QUEUED
      - note for staff: reason, summary, who has it or "waiting in the handover queue"
      - time of handover, responsible agent
 4. answer: ids and states only (handover.assignment = assigned | kept | queued)
```

Reason codes: `no_answer`, `customer_asked`, `complaint`, `technical`, `billing`, `sensitive`, `low_confidence`, `other` (anything else becomes `other`).

## Notification (existing mechanism only)
There is no e-mail or WhatsApp staff notifier in this system and none was invented. Staff are told through what the inbox already has:
the internal note, the "Follow-up" flag, the unread chat in the assigned agent's bell, and the **Human handover** page
(`/handover`, sidebar → Manage). If you want an e-mail/WhatsApp alert, that is a separate decision and a separate integration.

> **Phase 1 (migration 037)** adds priority, answer times, a preferred agent, Inbox notification records and badge / bell indicators: see `HUMAN_HANDOVER_PHASE1.md`. The browser polls only while the Inbox is open (the realtime publisher has no driver), so a closed Inbox is not reached.

## Human handover page
Tabs: all open · waiting for an agent · mine · closed. Each row: customer, reason, summary, responsible agent, handover time (and who closed it and when).
Visibility follows the inbox rules (number access; agents only see their own and, if enabled, unassigned chats). Supervisors (manager/admin) see all of their numbers.

* **Take it** (`POST /handover/claim`): assigns the chat to you if it is unassigned; refused if a colleague has it. The AI stays paused.
* **Resume AI** (`POST /handover/resume`): allowed for the agent who has the chat, or for staff with `agents.monitor` / `automation.manage`. Uses the existing `resumeAi()`,
  checks that the pause was really lifted, then closes the record (who, when, optional note). For *customer asked for a person, complaint, sensitive, billing* an explicit confirmation is required.
* The normal **Resume AI** button in the inbox now follows the same rule (holder or supervisor; confirmation for sensitive reasons); the handover record then closes itself ("AI resumed from the inbox").
* A later escalation of the same chat creates a new record; history is kept.

## Database
Migration `033_handover_events.php` → `handover_events` (no foreign keys). `open_key` UNIQUE = one open handover per conversation. Setting `handover_auto_assign` (default on; `0` = always queue).
Rollback `database/rollback/033_handover_events_down.sql` (run first, before 032).

## Failure handling
If the record cannot be written (table missing, DB error) the pause, note and follow-up flag have already happened and the answer is still `escalated: true` (`handover: null`): the customer is never left with the AI, and the error is logged.

## Not done / limits
* No external notifier (see above). No customer-facing "a colleague will contact you" message is sent by this code: if you want one, n8n can send it after `escalate` using the existing reply path.
* A manual "Take over" by an agent in the inbox does not create a handover record (it is not an AI escalation).
* The page's look was not verified in a real browser; server behaviour is tested over HTTP (41 checks, `tests/handover.php`).
* Production: needs migration 033 and a deploy; nothing was deployed.
