# Human handover — phase 1 (foundation)

Status: **implemented locally and tested on a throw-away database. Not committed, not deployed, nothing run on production.**
Scope: PHP-authoritative pause, handover record, assignment to a preferred agent, priority and answer time, duplicate protection, Inbox notification records and indicators.
**Not in this phase:** WhatsApp or e-mail notification of staff, Meta templates, staff/supervisor phone numbers, supervisor notification, enabling the n8n handover node, the status hook (`ConversationService::handleStatus`) and the Inbox resume rule (`ChatController::resumeAi`). Those two files are unchanged.

## What happens on an escalation
`POST /api/n8n/action` `escalate` (`priority` = `urgent` | `normal`, or `urgent_flag: true`; anything else = normal):

1. **AI pause** — `N8nService::pauseAi()` is one atomic `UPDATE … WHERE ai_paused=0`. Exactly one caller wins (tested with six parallel processes).
2. **Handover record** — one open record per conversation (`open_key` unique). A repeat never creates a second record. An urgent repeat raises a normal handover to urgent; priority is never lowered.
3. **Assignment**
   * the chat already has an agent → kept;
   * a preferred agent is chosen → that agent **only** if active, allowed on the number (role holds `conversations.reply`, number access) and online (heartbeat < 90 s); otherwise the chat **waits in the queue and nobody else is assigned automatically**;
   * no preferred agent chosen → the previous rule (`handover_auto_assign`).
4. **Answer time** — `sla_due_at` = now + 5 min (urgent) / 30 min (normal); both are settings (1–1440).
5. **Inbox notification record** — `handover_notifications`: `assigned` for the agent who holds the chat, or `queued` for the queue. Unique per handover/kind/channel/recipient.
6. The response says `human_notified: false` and `inbox_notification: "recorded"`. **No caller may tell a customer that a person was informed.**

## Settings (Human handover screen, permission `automation.manage`)
* **Preferred human CSR agent** — a dropdown of active users whose role may reply to customers (names and roles, no e-mail). Nothing is hardcoded or guessed: an authorised person selects Hira's own user. Invalid choices (missing, disabled, role without reply permission, not a number) are refused.
* **Answer within (min)** for urgent and normal. Non-numeric or out-of-range values are refused (urgent must not exceed normal).
* Every change is audit-logged (`handover.settings`); CSRF applies.

## Indicators
* `GET /api/notifications` has an additive `handover` block (count, urgent, overdue, up to 8 items; no customer message text). Who sees what follows the Inbox rules (`conv_scope`): a user sees handovers they hold and the waiting queue; supervisors (`agents.monitor` / `automation.manage`) also see other agents' handovers once they are **overdue**.
* A handover counts as waiting for a person until it is claimed, or an agent has written in the chat since it.
* Menu badge on "Human handover", bell entries, tab-title count, toast and the existing sound / desktop alert preferences.
* The screen shows priority, "answer due in / overdue by", the notification state and who is preferred.
* Opening the screen marks the agent's own notification "seen"; claiming or resuming marks it "resolved".

### Limits (read this)
* The browser polls only while the Inbox is **open in a visible tab**. An agent whose Inbox is closed is **not** reached; nothing is sent by WhatsApp or e-mail. That is phase 2 and needs separate approval.
* `RealtimePublisher` has no driver, so there is no push; earlier text that said "realtime inbox event" overstated this.
* An urgent request that arrives within milliseconds of another escalation of the same chat, before its handover record exists, cannot raise the priority (it stays normal, the handover still exists).
* Without migration 037 everything keeps working as before (no priority, no notification records); the screen shows no phase 1 columns.

## Resume (both paths now share one rule)
* `/handover/resume` and the Inbox **Resume AI** button (`/api/ai/resume`): only the agent who holds the chat, or `agents.monitor` / `automation.manage` (supervisors). A refusal on the button is HTTP 403 and is audit-logged as `conversation.ai_resume_denied`. A chat nobody holds can be released by a supervisor only.
* A handover opened for customer_asked / complaint / sensitive / billing needs an explicit confirmation on the button too (HTTP 422 `needs_confirmation`; the Inbox asks "are you sure" and resends with `confirm=1`).
* After a resume from the button the open handover is closed and its badge disappears (`HandoverService::closeResumed()`); the badge also ignores any chat whose AI is no longer paused.
* The rule lives in `HandoverService::mayResume()` / `resumeDenied()`; `ChatController::resumeAi` (review-approved edit) only calls it. Before migration 037 is applied the old behaviour is unchanged.
* Guard: `tests/n8n_guard.php` allows exactly two added pause/resume lines in `ChatController`; any other added/removed pause or resume line fails the old suites.

## Urgent-priority race (fixed in review)
Two escalations of one chat at the same moment (one normal, one urgent) used to be able to leave the handover at "normal": the loser of the atomic pause only raised an existing record, and could run before the winner had written it. Now the loser also calls the idempotent `record()` when the chat was paused by an AI escalation (one open record per chat, priority only ever raised), so the final priority is the highest requested whatever the order. Proven with 8 rounds x 6 parallel processes.

## Queue visibility (known risk)
Waiting handovers are chats nobody holds. With the setting `agent_see_unassigned` off (default), ordinary agents cannot see or claim them; only managers/admins can. The Human handover screen warns admins when the setting is off. The owner must check the setting in production before relying on the queue.

## Migration 037 report
`database/migrations/037_handover_phase1.php` (idempotent, additive):

| Object | Change |
|---|---|
| `handover_events` | + `priority` varchar(10) default `normal`, + `sla_due_at`, + `acknowledged_at`, + index `idx_handover_sla` |
| `handover_notifications` | new; FK to `handover_events` (cascade); unique `(handover_id, kind, channel, recipient_user_id)`; `recipient_user_id` 0 = the queue |
| `settings` | three keys with defaults in `Setting::DEFAULTS`; no row is written by the migration |

No conversation, message, assignment or pause data is touched. Existing handovers keep priority `normal` and no answer time.

Rollback: `database/rollback/037_handover_phase1_down.sql` (run **before** 033): drops the table and the three columns, deletes the three settings and the migration record. Handovers, assignments and pauses stay. Tested.

## Production steps (owner, only after review and approval)
1. Backup the database.
2. Read-only: `SHOW TABLES LIKE 'handover_events';` (must exist, migration 033), `SELECT name FROM migrations WHERE name LIKE '03%' ORDER BY name;`.
3. Deploy the code, then `php database/migrate.php` (applies only 037).
4. Human handover screen → choose the preferred agent (Hira's own user) and check the two times.
5. Nothing else changes: the n8n handover node stays disabled until a separate approval, so no escalation reaches PHP from n8n yet.

Read-only helper to find the user (names and ids only; do not paste e-mails):
`SELECT u.id, u.name, r.name AS role, u.status FROM users u JOIN roles r ON r.id=u.role_id ORDER BY u.name;`

## Rollback of the whole phase
Choose "not chosen" on the screen (or run the rollback SQL), redeploy the previous code. Chats already paused stay paused; resume them one by one, never in bulk.

## Tests
`tests/handover_phase1.php` (100 checks, incl. race, resume authorization, stale badge, queue visibility): migration and idempotence, settings authorization and validation, assignment (online, offline, stale heartbeat, not chosen, missing / disabled / ineligible user, already assigned), priority and answer time, duplicates, parallel pause, response contract, no AI reply after escalation, notification records and indicator visibility per user, acknowledgement, resume authorization, and operation without migration 037. Existing suites were rerun; three scope guards were widened to allow the approved migration 037 only (`ai_employee_status`, `ai_task_commands`, `support_agents`), and `migration_check` gained the 037 rollback step.
