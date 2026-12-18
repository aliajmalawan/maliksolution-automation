# Controlled n8n verification plan — `rules_ai` (NOT yet executed)

Status: **prepared, not run.** Nothing in this plan has been executed against a real n8n, Meta or a customer. The automated tests only prove that an
unmatched message is queued in `n8n_outbox`; they do not prove that the Master AI Automation / Hira workflow answers it correctly.

## 0. Preconditions (all must be true, otherwise stop)
1. A **dedicated test WhatsApp number** that is its own row in `whatsapp_channels` (its own Phone Number ID). Never the production number (local id 44 "Malik Solutions").
2. A **staging** copy of the inbox (own database, own `.env`) or a maintenance window agreed by the owner; migration 035 applied there first.
3. n8n: the existing Master AI Automation workflow, **unchanged**, reachable through the existing webhook path. No second Master workflow, no second WhatsApp trigger.
4. Test customers are the owner's own phones only. No real customer conversation is used or replayed.
5. Back up the staging database; note `SELECT automation_mode FROM whatsapp_channels` for every number so it can be restored.

## 1. Setup
- Rules Assistant → assign **only** the test number, tick “hand to CSR Agent” (mode `rules_ai`); agent enabled; automation master on.
- Rules: one FAQ rule `fee` → “Fees start at 5000”. Welcome and away messages OFF for the first pass.
- Confirm on the AI Employees dashboard: Rules Assistant shows the test number and a real state; Channels page shows “Rules → CSR Agent”.

## 2. Cases (owner phone → test number)
| # | Action | Expected | Check |
|---|---|---|---|
| 1 | Send “what is the fee” | exactly ONE reply (the rule text), no AI reply | chat shows 1 outgoing; `rules_log` `rule:<id>=replied`; no `route:csr` row; no `n8n_outbox` row for that wamid |
| 2 | Send “tell me about hostels” | rules stay silent, ONE AI reply from n8n | `rules_log` `none=no_match`, `route:csr=routed_csr`; one `n8n_outbox` row `message.received` (status sent); one `sender_type='ai'` message |
| 3 | Reply by hand in the inbox, then send a rule keyword and an unmatched text | takeover (`ai_paused=1`): no automatic reply of either assistant | `rules_log` `guard=skipped_takeover`; no new outbox row |
| 4 | Use the existing Pause AI, send unmatched text; then Resume and send another | silent while paused; AI answers after resume | no outbox while paused; one after resume |
| 5 | Resend the same inbound webhook payload (Meta retry replay on staging) | no second reply, no second event | one outbox row per wamid; one `route:csr` per message |
| 6 | Pause the Rules agent (AI Employees) and send “fee” | the message goes to the CSR Agent, number is not silent | `guard=skipped_agent_off`, then `route:csr` |
| 7 | Switch AI auto-reply off, send unmatched | nothing sent, `csr_not_sent` logged, chat visible to a human | `route:csr=csr_not_sent` with reason |
| 8 | With welcome ON, send a first message that is unmatched | welcome only; no AI reply to that same message | `builtin:welcome=replied`, no `route:csr` |
| 9 | Hira / Master duplicates: for cases 1–8 count outgoing messages per inbound message | never more than one | `SELECT conversation_id, COUNT(*) FROM messages WHERE direction='out' AND timestamp > <start> GROUP BY 1` compared with the inbound count; n8n execution list shows ONE execution per forwarded message and none for rule-answered ones |
| 10 | Channel preservation | every outgoing message leaves through the test number's Phone Number ID | `messages.channel_id` = test channel; the event payload `channel_id` = test channel |
| 11 | Second number in `rules` or `ai` mode at the same time | unaffected | its messages behave exactly as before |

## 3. Pass criteria
All 11 rows as expected, **zero** double replies, `n8n_outbox` has no `failed` row, and nothing appears in the API Logs that contains a token or secret.

## 4. Roll back
`UPDATE whatsapp_channels SET automation_mode='<noted value>' WHERE id=<test id>;` (or the Channels page selector). Migration rollback only if needed: `database/rollback/035_rules_ai_mode_down.sql`.

## 5. Reporting
Record date, tester, staging build, result per row and the SQL evidence. Only after a fully passing run may the feature be described as verified end to end.
