# Rules Assistant

The Rules Assistant is the built-in, no-AI auto-replier of the Unified Inbox. It answers **only** messages that match an
**enabled** rule (greetings, keywords, FAQs, welcome, away, basic support instructions). Everything else is left for a human agent.
It is part of `AutomationService` (it runs after an inbound message is stored). It does **not** use or replace the message
template system, and it never calls n8n, Claude or any external service except the normal WhatsApp send.

Page: **Automation → Rules Assistant** (`/automation/rules`, administrators only, permission `automation.manage`).

## 1. How a message is handled

```
inbound text message on a number whose mode is "rules"  (master "Automation enabled" must be on)
 1. optional auto-assign                      (unchanged)
 2. built-in Welcome / Away SETTINGS          (unchanged; now also logged)
 3. Rules Assistant:
      evaluate every rule for this number, in order of priority
      → first rule that matches AND is not on cooldown sends its reply   (ONE rule reply per message)
      → nothing matches → logged as "no_match", nothing is sent, the chat stays for the agents
```

Number modes stay exclusive: `rules` (this assistant), `ai` (n8n / CSR Agent), `off`.

## 2. Rule fields

| Field | Meaning |
|---|---|
| Name | label shown in the list and in the log |
| Type | Keyword, Greeting, FAQ, Support instruction (all phrase based) · Welcome (customer's first message) · Away (outside business hours) |
| Keywords / phrases | one per line; any of them matches. Welcome/Away need none |
| Match | **whole word / phrase** (default, never matches inside another word) · **exact** (whole message) · **starts with** · **contains anywhere** (needs ≥ 4 characters per phrase) |
| Applies to | one WhatsApp number, or all numbers |
| Priority | lower number is checked first (default 100). A rule for one number beats an "all numbers" rule of the same priority, then the older rule |
| When | any time / only inside / only outside business hours (Welcome defaults to inside, Away to outside) |
| Repeat after (minutes) | per-chat cooldown for this rule; 0 = may repeat (the old behaviour). New rules default to 60 |
| Enabled | switch in the list; a disabled rule never matches |

Matching is case-insensitive, ignores punctuation and extra spaces, and works for any script (English, Roman Urdu, Urdu).
Rules created before this change keep working unchanged (type keyword, priority 100, no cooldown, their old match type).

## 3. Business hours and timezone

Set on the same page (days, opening, closing, timezone); stored in the existing settings `hours_days`, `hours_start`, `hours_end`,
`timezone`, so System Settings and this page edit the same values. Closing earlier than opening is an overnight shift.
Validation: valid timezone, `HH:MM`, different open/close times, at least one day.

## 4. Test / simulation

"Test a message" runs the **same evaluation code as live traffic** and shows, for every rule, whether it applied and why not
(disabled, wrong hours, not first contact, no phrase matched, or beaten by a higher priority). You can pick the number, a
date/time (in the business timezone) and "first message". It sends nothing, stores nothing and writes no log row. It also warns
when the master switch is off or the chosen number is not in rules mode.

## 5. Match log and duplicate prevention

Table `rules_log` (page section "Which rule matched which message"): conversation, number, rule, matched phrase, outcome
(`replied`, `no_match`, `skipped_cooldown`, `failed`), reply message id. **It never stores the customer's text** (that stays in `messages`).

* `UNIQUE (message_id, rule_key)` — the row is claimed **before** sending, so a re-processed webhook cannot answer the same message twice.
* Per-chat cooldown per rule (see above). If the best rule is on cooldown, the next matching rule may answer.
* One rule reply per message.
* Every reply is still a normal `messages` row (`is_auto=1`, `sender_type=automation`) and a task of the *Rules Assistant* agent.

## 6. Database

Migration `031_rules_assistant.php` (additive, idempotent): new columns on `automation_rules`, `match_type` gains `word`,
new table `rules_log`. Rollback `database/rollback/031_rules_assistant_down.sql` (run **before** 030): drops the log and the new columns;
rules (keyword, reply, channel, active) are kept; `word` rules become `contains`. If migration 031 is not applied yet, the code
falls back to the old single-rule matching (it does not crash).

## 7. "No rule matches → route to the CSR Agent" — NOT implemented, needs approval

Today a number is **exclusively** `rules` or `ai`. `N8nService::aiAllowed()` (protected) only allows an AI answer on a number whose
`automation_mode` is `ai`, and `N8nService::enqueueInbound()` (protected) only queues `message.received` for such a number. So
a message that matches no rule on a `rules` number can never reach the CSR Agent without changing protected code.
What happens instead (verified by tests): the miss is logged as `no_match`, nothing is sent, the chat stays in the inbox for an agent.

Smallest safe design, **requires separate approval** because it edits `N8nService.php` (a protected file):

1. add a fourth mode `rules_ai` to `N8nService::MODES` (and to the number-mode selector);
2. `aiAllowed()` accepts `rules_ai` **but only for messages the Rules Assistant marked `no_match`** (checked via `rules_log`, so a matched message never also goes to the AI);
3. `ConversationService` enqueue ordering: evaluate the rules first, enqueue to n8n only on no-match.

Step 3 touches `ConversationService` (also protected). Until this is approved nothing in the n8n queue, the Master workflow or the CSR Agent changes.

## 8. Not done / limits

* Browser look and feel of the new page was **not** verified in a real browser (HTML is rendered and its server behaviour tested over HTTP; the JS is syntax-checked only).
* No end-to-end test against the real WhatsApp API or production; the sends go to a local test double.
* The older rule form on the Automation page still exists and still works (it creates a plain keyword rule); the new page is the full manager.
* Live in production only after the owner applies migration 031 and deploys; nothing was deployed.
