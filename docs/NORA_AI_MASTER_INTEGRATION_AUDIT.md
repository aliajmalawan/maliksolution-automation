# Nora AI — Master workflow integration audit

Scope: local files only. n8n, production, the database and every external API were not contacted. "Verified" = read in code or in the export; anything about live behaviour is not verified.

## 1. Inputs
| Input | Finding |
|---|---|
| Master export | **Not in the project root** (the brief said it was). Used `Downloads/Malik Solution - Master AI Automation (1).json`: 19 Dec, 189 nodes, id `qSjXRAWFgY9pq2dg`, active, executionTimeout 300. |
| `Downloads/Malik Solution - Master AI Automation.json` | 9 Dec, **170 nodes**, old instance. Rejected by the build script. |
| Nora task workflow | `docs/n8n/nora_ai_task_orchestrator.json`, 36 nodes, inactive, placeholder credential and prompt. |

## 2. Verified contracts
- **PHP → n8n** (`N8nService`): POST to the Master webhook with `X-Awan-Signature`; events `message.received`, `message.sent_by_agent`, `lead.created`. Only text messages are queued, and only when the channel mode, the master AI switch, the channel and the conversation allow it (`aiAllowed()`). `rules_ai` queues only when no rule matched.
- **Webhook** (`public/webhooks/whatsapp.php`): stores, answers 200, processes, then dispatches up to 5 events.
- **Reply** `POST /api/n8n/reply`: `reply_id, conversation_id, contact_id, channel_id, phone, text`. Refuses with 409 when paused / not AI mode; a known `reply_id` never sends twice.
- **Actions** `POST /api/n8n/action`: `csr_knowledge` (approved entries only), `escalate` (pauses AI, records a handover), and others. **There is no `assign_conversation` action.**
- **Task callback** `POST /api/n8n/agent-task` (`AiAgentService::handleApi`). Task URL config rejects the Master path.
- **Migration 036**: one `ai_agents` row, `nora-ai-csr`. It does not put Nora into any messaging path.

## 3. Findings in the existing Master
(Finding 1 is fixed in the integrated file: the send decision is now fail-closed on the Inbox answer. The direct-to-Meta EduPortal PDF, which skipped the Inbox, is gated the same way. The live Master is unchanged.)
1. **Pause gates disagree.** `Build Conversation Context` honours only `ai_handover` pauses younger than 6 h; `Final Send Gate` blocks on any latest `ai_paused=true` row, forever. The answer is generated and never sent. The 18 Dec data-table backup had 1 such conversation out of 16.
2. **Hira handover is mock.** `assign_mode=mock`; the live node is disabled and calls `assign_conversation`, which PHP does not have.
3. **Escalation does not pause the AI.** `Save Conversation State` always writes `ai_paused=false`, although the handover email text says AI is paused (those Gmail nodes are disabled).
4. `Get row(s)` has no outgoing connection but runs before `Is AI Paused`; if it fails, no reply is produced.
5. `Pause AI (Human Takeover)` needs an `automation.pause` event that PHP never sends.

## 4. Deduplication (audit of the existing behaviour, preserved)
Check `event_id` → insert → read back → earliest row wins; a second marker `<event_id>:reply` blocks a second send; PHP also refuses a repeated `reply_id`. Weak point: an execution that registers an event and then fails leaves it "processed", so a retry is skipped. The task branch uses the same pattern on its own table and has the same limit.

## 5. Auto-reply outage
Root cause **not confirmed** (no production or n8n access). Finding 1 explains single silent chats, not a total stop. Next step: send a test text from a non-owner number and check n8n Executions, plus the read-only SQL already provided to the owner.

## 6. Owner assistant and PDF (fixed in the integrated file)
The live Master's `send_whatsapp_message` tool sends to any number past every Inbox check; its PDF branch marks the file as sent before Meta answers and can send it twice for parallel messages. Both are changed only in the integrated file. The backup copies of the two sub-workflows (`eduportal_crm`, `drive_read_file`, 18 Dec) contain no WhatsApp call; the live versions were not inspected.
