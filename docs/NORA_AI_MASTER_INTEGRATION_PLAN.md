# Nora AI — integration plan and change report

Status: **built and simulated locally. Not imported, not activated, not deployed.**

## Build
```
node scripts/build_nora_master.js ["path/to/Master export.json"]
node tests/nora_master_integration.js
```
Output `docs/n8n/malik_master_nora_ai_integrated.json` is **gitignored**: it contains the export's phone numbers and internal prompts. Rebuild from a fresh export if the live Master changed after 19 Dec.

## Node counts
189 original + 6 customer branch + 38 task branch = **233**. All 189 originals are byte-for-byte the same objects.

## Added — customer branch
| Node | Purpose |
|---|---|
| Nora · Knowledge Search | `csr_knowledge` (read only, 10 s, failure tolerated) |
| Nora · Build Context | router context + approved knowledge |
| Nora · CSR Agent | customer-facing AI CSR; same output contract `reply, escalate_to_human, urgent, ticket, lead` |
| Nora · Chat Model | same model and credential reference as `Agent Model` (45 s, 1 retry) |
| Nora · Needs Inbox Handover? | CSR escalation, not a test event |
| Nora · Escalate in Inbox | **disabled**; calls `escalate` after the reply was delivered |

## Added — task branch (`Nora · Task · …`)
The 36 orchestrator nodes plus `Register Event` and `Read Event Rows`. No connection to customer nodes. **Task webhook disabled.** Changes against the standalone file: Data Table dedup instead of static data; retries reduced (running 2, completed 3, failed 3; worst case 265 s < 300 s); model `gpt-6-luna` with the existing credential reference; prompt filled in; webhook/report credential set to the existing Header Auth reference.

## Modified (complete list)
1. `Route to Agent`, CSR output: `CSR Support Agent` → `Nora · Knowledge Search`.
2. `Save Conversation State`: one extra target, `Nora · Needs Inbox Handover?`.
3. Top-level `active: false`.

`CSR Support Agent` stays in the file, without input, for rollback. Workflow name, settings, webhook path, credentials, Final Send Gate, Sales, Technical, General and all Hira nodes are unchanged.

## Behaviour
- **Routing:** router `csr` → Nora. Other routes as before. The first message of a new contact still gets the fixed welcome.
- **Language:** Nora answers in the router's language (Urdu / Roman Urdu / English).
- **Facts:** only from approved knowledge or a human agent's earlier messages. **This is stricter than the old CSR agent.** With few approved entries Nora will often ask one question or escalate.
- **Escalation to Hira:** Nora sets `escalate_to_human`; the existing Hira flow runs as configured (**mock**). A real handover happens only when `Nora · Escalate in Inbox` is enabled; PHP then decides the assignee or queue, which **may not be Hira**.
- **Pause / takeover:** existing gates and PHP 409 refusal, unchanged (see audit finding 1).

## Missing configuration (nothing was invented)
| Needed | For |
|---|---|
| Approved entries in the Inbox knowledge base (migration 030) | useful Nora answers |
| n8n Data Table `nora_task_events` (string columns `event_id`, `execution_id`); put its id in place of `REPLACE_WITH_NORA_TASK_EVENTS_TABLE_ID` | task branch only |
| Check that the "Header Auth account" credential uses header name `X-Awan-Signature` | the export does not contain it |
| Decision on real handover (enable node) and on Hira's Inbox user id | escalation |
| AI Tasks webhook URL in the Inbox | task dispatch — deliberately not set |

## Activation (owner, only after approval)
1. Export the live Master again and compare with the 19 Dec file; rebuild if different.
2. Keep that export as the rollback file.
3. Import the integrated file as a **new** workflow. Do not import into the open Master (nodes would be duplicated).
4. Check credentials and Data Table references; confirm the WhatsApp Trigger is disabled.
5. Deactivate the old Master, then activate the new one (same webhook path: never both).
6. Test with your own non-owner number.

A new workflow starts with empty static data: auto-reply is on, daily counters restart, and the EduPortal PDF limit (once per 24 h) restarts.

## Rollback
Deactivate the new workflow and activate the untouched old Master (or import the backup from step 2). If the handover node was enabled, chats it paused stay paused: resume them one by one in the Inbox. No PHP or database change has to be undone.

## Later, only with approval
- Make `Final Send Gate` use the same pause rule as `Build Conversation Context`.
- Enable the handover node, then the task branch.
