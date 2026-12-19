# Nora AI — integration plan and change report

Status: **built and simulated locally. Not imported, not activated, not deployed.**

## Build
```
node scripts/build_nora_master.js ["path/to/Master export.json"]
node tests/nora_master_integration.js
```
The source is **pinned by SHA-256** (`SOURCE_SHA256` in the build script). Any other export is refused: review it, then change the value on purpose.

Output `docs/n8n/malik_master_nora_ai_integrated.json` is **gitignored**: it contains the export's phone numbers and internal prompts. Rebuild from a fresh export if the live Master changed after 19 Dec.

## Node counts
189 original + 22 customer branch + 38 task branch = **249**. 179 originals are identical; 10 are modified (listed below).

## Added — customer branch
| Node | Purpose |
|---|---|
| Nora · Knowledge Search | `csr_knowledge` (read only, 10 s, failure tolerated) |
| Nora · Build Context | router context + approved knowledge |
| Nora · CSR Agent | customer-facing AI CSR; same output contract `reply, escalate_to_human, urgent, ticket, lead` |
| Nora · Chat Model | same model and credential reference as `Agent Model` (45 s, 1 retry) |
| Nora · Needs Inbox Handover? | CSR `escalate_to_human` **or** `urgent` (one decision, one call), not a test event |
| Nora · Escalate in Inbox | **disabled**; calls `escalate` after a delivered reply, or when the reply could not be delivered (WhatsApp 502, 24 h window) |
| Nora · Check Escalation Result | `recorded` only if the Inbox confirms pause + handover record; disabled call = `not_sent` |
| Nora · Log Escalation Outcome | row in `csr_activity_log` (`escalation_recorded` / `_failed` / `_not_sent`) |
| Nora · Escalation Failed? + Nora · Escalation Error | a failed call makes the execution fail (error workflow) |
| Nora · Inbox Pause Check | `csr_context` immediately before the send decision, all routes (2 tries) |
| Nora · PDF Claim / Claim Rows / Claim Owner? | one open claim per number in `csr_outbox` (`agent=pdf`), accepted send blocks 24 h |
| Nora · PDF Permission Check / Gate / Blocked? / Log PDF Blocked | permission right before the send; `pdf_blocked` / `pdf_unverified` |
| Nora · PDF Delivery Result / Log PDF Delivery | `pdf_accepted` (Meta message id) or `pdf_failed` (numeric codes only) |
| Nora · Permission Check Failed? / Permission Check Error | unverifiable permission ends the execution with an error (no customer data in it) |

## Added — task branch (`Nora · Task · …`)
The 36 orchestrator nodes plus `Register Event` and `Read Event Rows`. No connection to customer nodes. **Task webhook disabled.** Changes against the standalone file: Data Table dedup instead of static data; retries reduced (running 2, completed 3, failed 3; worst case 265 s < 300 s); model `gpt-6-luna` with the existing credential reference; prompt filled in; webhook/report credential set to the existing Header Auth reference.

## Modified connections
| Connection | Before | After |
|---|---|---|
| `Route to Agent` CSR output | `CSR Support Agent` | `Nora · Knowledge Search` |
| `Re-check Pause State` | `Final Send Gate` | `Nora · Inbox Pause Check` → `Final Send Gate` |
| `EduPortal PDF Check` | `Send EduPortal PDF` | claim → permission → `Send EduPortal PDF` or blocked log |
| `Send EduPortal PDF` | no output | delivery result → log |
| `send_whatsapp_message` → `Owner Assistant` (AI tool) | connected | removed |
| `Save Conversation State` | 5 targets | + handover check, + permission-failure check |
| `Log Send Skipped` | Hira undelivered | + handover check, + permission-failure check |

## Modified original nodes
| Node | Before | After |
|---|---|---|
| `Final Send Gate` | blocked on any n8n pause row; never asked the Inbox | fail-closed policy below |
| `AI Assistant` prompt | "team will contact you", "exact quote", "we have sent you our pricing plan" | no promise, no claim that the PDF was sent; offers the existing EduPortal phone number for demos |
| `Sales & Lead Agent` prompt | "team will contact them to confirm a demo", "team will confirm" | request "is noted", "figure not available here", honesty rule |
| `Technical Support Agent` prompt | "team will share an accurate quotation" | "exact price is not available here", honesty rule |
| `Clarify or Human Handover` | "team member will get back to you shortly" (3 languages) | "cannot be resolved here" (3 languages) |
| `Parse Agent Output` fallback | "our team will reply shortly" | "could not prepare an answer, please send again" |
| `Wrap General Reply` fallback | "our team will reply shortly" | same neutral text |
| `send_whatsapp_message` | enabled AI tool, sent straight to Meta | **disabled** |
| `Owner Assistant` prompt | instructed direct WhatsApp sending | instructions removed; "sending is not available", drafts only |
| `EduPortal PDF Check` | marked the PDF as sent in static data before sending | no marker; the 24 h rule uses confirmed records |

Also top-level `active: false`. `CSR Support Agent` stays, without input. Hira nodes, welcome message, name, settings, webhook path and credentials are unchanged.

## Permission policy (fail closed)
A reply is sent only when **all** hold: `csr_context` answers HTTP 200, `ok:true`, `ai_may_reply` is the boolean `true`; n8n "auto" is on; no AI-escalation hold younger than 6 h; not already sent; not a test event. Anything else blocks. A failed check is logged as `skip_inbox_unverified` and the execution fails. Human pause, takeover and the master switch are decided by the Inbox only; old n8n pause rows are overridden only by an explicit `true`. An expired AI escalation also needs that `true`.

**Operational consequence:** if `csr_context` is missing or failing on production, **no AI reply is sent at all**. Verify it before activation.

The PDF uses the same check right before it is sent.

## Owner messaging
The assistant can no longer send WhatsApp. Messages to customers must go through the **Unified Inbox** (or the owner command `follow up <number>`), both of which use the PHP reply pipeline and its pause, master-switch and window checks. No other direct Meta path was added. Email tools are unchanged (disabled).

## PDF delivery rules
- Triggered by a keyword in the customer's message; at most one accepted send per number per 24 h.
- Claim → permission check → send → record. Blocked, unverifiable and failed attempts do not count toward the 24 h.
- `pdf_accepted` means Meta returned a message id. **It is not proof of delivery**: the PDF is sent outside PHP, so the Inbox has no message row and delivery/read statuses are not tracked.
- No retry of the send itself. A timeout is recorded as failed although Meta may have accepted it; a later request could then send a second copy.
- If the outcome row cannot be written, the claim blocks for 10 minutes; after that a duplicate is possible.
- Data table writes are immediate, so a later execution failure keeps the record. Workflow static data is not used for this any more.

## Messaging window (from the PHP code)
| Path | Behaviour |
|---|---|
| Text via `/api/n8n/reply` or the Inbox, last customer message < 24 h | normal text |
| Text, window closed, number has a usable "after 24 hours" template (approved, visible, at least one variable) | **sent as that template**, the answer goes into its last variable (up to 1024 characters) |
| Text, window closed, no such template | PHP refuses: 422 `window_closed` |
| Meta refuses the send | PHP marks the message failed, 502; n8n does not retry |
| EduPortal PDF | no window check and no template fallback; it goes straight to Meta, normally right after the customer's message. A rejection is recorded as `pdf_failed` |

Not verified: Meta's live rules and error formats, and how the n8n WhatsApp node reports errors.

## Human assignment and notification — pending
Nobody is assigned to Hira and nobody is notified. The handover node is disabled; while it is disabled the AI is **not paused** and keeps answering after `escalate_to_human` or `urgent`. Real assignment and notification need a PHP change (preferred agent setting, notification with delivery status) and the owner's approval. Hira's n8n configuration is unchanged.

## Messaging paths
| Path | Protection |
|---|---|
| `Send Reply via Inbox API` | gate above + PHP refusal |
| `Send EduPortal PDF` | permission gate (direct to Meta) |
| Follow-up, follow-up acks, owner replies | `/api/n8n/reply`: PHP enforces pause and master switch |
| `send_whatsapp_message` (owner-only assistant tool) | **not gated**: direct to Meta on the owner's instruction |
| Other WhatsApp send nodes | only reachable from the disabled WhatsApp Trigger, or disabled |

## Behaviour
- **Routing:** router `csr` → Nora. Other routes as before. The first message of a new contact still gets the fixed welcome.
- **Language:** Nora answers in the router's language (Urdu / Roman Urdu / English).
- **Facts:** only from approved knowledge or a human agent's earlier messages. **This is stricter than the old CSR agent.** With few approved entries Nora will often ask one question or escalate.
- **Escalation:** Nora sets `escalate_to_human`; the existing Hira flow runs as configured (**mock**). A real handover happens only when `Nora · Escalate in Inbox` is enabled; PHP then decides the assignee or queue, which **may not be Hira**.
- **No claim of notification:** all active customer texts were rewritten to promise nothing. Nobody is notified today (mock Hira, Gmail nodes disabled, handover node disabled). The welcome message still says "Our team is here to answer your queries". Model compliance with the prompts needs live testing.
- **Pause / takeover:** see the permission policy above.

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
- Enable the handover node, then the task branch.
