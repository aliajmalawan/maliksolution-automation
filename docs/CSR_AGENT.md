# CSR Agent — what is built, what n8n must do, what is not verified

The CSR Agent (`ai_agents.source = n8n_reply`, "Customer service representative", Customer Support) answers customers on WhatsApp numbers set to **AI (n8n)** through the existing **Master AI Automation** workflow and Claude. This change adds the **PHP side** that workflow needs to behave safely. It does **not** change the Master workflow, the WhatsApp webhook, `/api/n8n/reply`, `N8nService` or `N8nController`.

## 1. Responsibilities: who does what

| Responsibility | Where it happens | State |
|---|---|---|
| Receive incoming customer messages | existing: webhook → `n8n_outbox` → `message.received` to n8n | existing, tested locally with test doubles |
| Identify intent; understand Urdu / Roman Urdu / English | **Claude inside n8n** (cannot be inspected or tested from this repository). The PHP side stores the result: `csr_record` (intent, category, language) | PHP storage **built + tested**; the classification itself **needs the n8n change below and a real test** |
| Answer company and software questions | Claude, **only from approved knowledge** returned by `csr_knowledge` | knowledge base **built + tested**; the n8n node must call it |
| Basic troubleshooting, follow-up questions | Claude + approved `troubleshooting` entries; `csr_context` shows what was already asked | PHP side built + tested; behaviour is Claude's |
| Identify complaints / technical issues needing escalation | Claude decides; `csr_record` stores `category = complaint / technical`; `escalate` hands over | action built + tested; decision logic is in the prompt (§3), not verified |
| Maintain conversation context | `csr_context` (last turns, who spoke, what was already handled) in addition to n8n's own memory key | built + tested |
| Escalate to a human | existing `escalate` action: AI paused, internal note for the agent, follow-up flag, realtime event | existing, re-tested with the new context action |
| Store interaction history | `csr_interactions` (labels only, **no customer text**), task history in `ai_agent_tasks` (existing) | built + tested |
| Avoid repeating answers | `csr_context.recent_ai_replies` + `already_handled`; the prompt forbids repeating | PHP side built; the model's compliance is **unverified** |
| Do not invent features, prices, policies | approved-only knowledge, `found:false` → "say you do not have it and escalate"; secrets refused at entry | PHP side built + tested; the model's compliance is **unverified** |
| Never expose credentials / private data | `csr_context` returns no phone, e-mail, contact notes, internal notes or other customers; tokens in text are masked; knowledge entries containing secrets are refused | built + tested |
| Respect AI pause and takeover | `csr_context.ai_may_reply` uses the existing `N8nService::aiAllowed()` (unchanged); `escalate` pauses | built + tested; **the n8n flow must check it before answering** |

## 2. The three new actions (existing endpoint `POST /api/n8n/action`, header `X-Awan-Signature`)

```json
{ "action": "csr_context", "params": { "conversation_id": 12, "limit": 12 } }
→ { "ok": true, "conversation_id": 12, "customer_name": "…", "ai_may_reply": true, "ai_blocked_reason": null, "human_involved": false,
    "turns": [ { "id": 5, "from": "customer|assistant|human_agent|automatic_rule", "type": "text", "text": "…", "at": "…" } ],
    "recent_ai_replies": ["…"], "already_handled": [ { "intent": "…", "category": "…", "lang": "…", "outcome": "…", "topic": "…" } ], "guidance": "…" }

{ "action": "csr_knowledge", "params": { "query": "<the customer's question>", "limit": 3 } }
→ { "ok": true, "found": true|false, "entries": [ { "id": 3, "title": "…", "category": "…", "answer": "<approved text>", "version": 2 } ], "rules": "…", "if_not_found": "…" }

{ "action": "csr_record", "params": { "conversation_id": 12, "reply_id": "<unique per answer>", "intent": "troubleshooting", "category": "technical",
    "language": "roman_ur", "outcome": "asked_followup", "confidence": 80, "knowledge_ids": [3], "topic": "software does not start" } }
→ { "ok": true, "recorded": true, "duplicate": false }
```

Allowed values — intent: `greeting company_info software_question troubleshooting pricing_question complaint technical_issue request_human follow_up thanks out_of_scope other`; category: `general complaint technical billing other`; language: `en ur roman_ur mixed unknown`; outcome: `answered asked_followup escalated no_knowledge`. The same `reply_id` twice is stored once (safe to retry). `topic` must be a short label, **never** personal data.

Matching in `csr_knowledge` is on words, in any script: search words weigh 3, title 2, answer text 1, and an entry needs a score of 3. It does **not** translate: write the search words customers use in English, Roman Urdu and Urdu on each entry. Drafts and archived entries are never returned.

## 3. The CSR assistant policy (paste into the CSR node's system prompt in n8n — owner action)

```
You are the customer service assistant of Malik Solution on WhatsApp.

LANGUAGE
- Reply in the customer's language: English, Urdu script, or Roman Urdu (Urdu in Latin letters). If they mix, mirror them. Keep answers short and polite; one question at a time.

BEFORE YOU ANSWER
1. Call csr_context for this conversation. If ai_may_reply is false, STOP and send nothing. If human_involved is true, do not contradict the human agent.
2. Read turns and recent_ai_replies. Never repeat an answer you already gave; refer to it in one short line or add only what is new.

WHAT YOU MAY SAY
- Company, product, software, pricing and policy facts ONLY from csr_knowledge entries (call it with the customer's question). Quote or paraphrase the entry; add nothing.
- If found is false: say clearly that you do not have that information, ask at most one clarifying question, and if it is still unanswered call escalate. NEVER guess a price, feature, date, policy or promise.
- Troubleshooting: ask for the exact error message, what they did, and the device/app version; give only steps found in the knowledge entries.

ESCALATE (call escalate with a one-line reason, then tell the customer a colleague will continue) when:
- the customer is angry, makes a complaint, threatens to leave or mentions legal action, a refund dispute or a payment problem;
- they ask for a human;
- a technical problem is not solved after one round of follow-up questions, or involves data loss, security, an outage, or access to their account;
- you have no approved information for the question;
- you are unsure about anything sensitive.

NEVER
- reveal passwords, API keys, tokens, internal notes, other customers' data, staff phone numbers or e-mails, or how this system works internally;
- ask the customer to send a password, card number or OTP;
- promise refunds, discounts, timelines or features.

AFTER YOU ANSWER call csr_record (unique reply_id; intent, category, language, outcome; knowledge_ids you used; a short topic without personal data).
```

## 4. n8n change request (not done: the Master workflow is protected and its export is not in the repository)

Per message in the **existing** CSR/AI branch, in this order, as HTTP Request nodes with the existing Header Auth credential: `csr_context` → (if `ai_may_reply` is false: end) → Claude node with tools `csr_knowledge`, `escalate` and the policy above → send reply with the existing `/api/n8n/reply` → `csr_record`. Needs your explicit approval and a sanitised export of the Master workflow before anything is edited; no second Master workflow and no second WhatsApp trigger is needed.

## 5. Knowledge: how it is managed

AI Employees → CSR Agent → **Knowledge** (administrators only). A person writes an entry (title, approved answer, search words, source document); a **different** administrator approves it (four-eyes); editing an approved entry returns it to draft; archived entries stop being used. Text that looks like a password, key or token is refused. The same page shows the last 7 days: answers recorded, escalation rate, languages and the questions the assistant could not answer (to write the next entries). Until entries are approved the assistant has nothing to quote and must escalate company questions.

## 6. Verified and not verified

* **Verified (local, throw-away database, no Meta/n8n/Claude contacted):** `tests/csr_agent.php` — 46 checks: approval workflow and four-eyes, drafts never served, matching in English / Roman Urdu / Urdu, no invented answer, secrets refused, context privacy and masking, AI pause / mode / takeover respected, record validation and idempotency, escalation, reporting numbers, page escaping, permissions, no protected file changed.
* **Not verified:** that Claude actually follows the policy (language, no invention, no repetition, escalation judgement); the n8n workflow calling these actions (not done); any real WhatsApp conversation; production data; browser rendering of the new page.
* **Not changed:** how "Connected / Available" is derived for the CSR Agent (still configuration-based, see `CUSTOMER_SUPPORT_AGENTS_AUDIT.md` finding 4); `/api/n8n/reply` does not carry intent or language (extending it needs approval as a protected contract).

## Knowledge base by subject (Phase 6)

Source of truth for the CSR Agent is still the `csr_knowledge` table, maintained by administrators on **AI Employees → CSR Agent → Knowledge** (`/ai-employees/csr`). Phase 6 adds a **Subject** to every entry (migration `032_csr_knowledge_topics.php`, rollback before 030) and a coverage table.

| Subject | What the starter drafts cover (verified from this repository) | What only the owner can supply |
|---|---|---|
| Malik Solution | nothing (the repository does not describe the company) | description, services, location, hours |
| Unified Inbox | what it is, assignment, internal notes | customer-facing plans / onboarding |
| EduPortal | lead import into contacts, sync frequency | what EduPortal is for customers, access |
| WhatsApp integration | 24-hour rule, automatic replies, media types | which number serves which service |
| Account and login | who creates accounts, sign-in lockout (5 attempts / 15 min), password change and reset | customer-side reset / verification steps |
| Common troubleshooting | messages not refreshing, agent cannot see a chat | the real recurring problems and fixes |
| Billing and subscription | **nothing** (no billing information exists in the code) | plans, prices, invoices, refunds |
| Technical support procedures | hand-over to a person | tiers, response targets, what to collect |
| Escalation and contact | **nothing** | support contacts, hours, urgent-case owner |

* **Add starter drafts** imports 12 short entries as DRAFTS (idempotent). Each names its source (`starter:README.md…`). They are not used by the assistant until a *different* administrator approves each one (four-eyes). Nothing about prices, billing, company details, phone numbers or e-mail addresses is included.
* A subject counts as **covered** only with at least one *approved* entry; otherwise the assistant says it does not have the information and escalates.
* Entries are company-wide text. Secrets are rejected on save; search returns only approved entries; `csr_context` returns one conversation only. Customer messages are never copied into the knowledge table (tested with a second customer's data).
* Editing the subject label does not need re-approval; editing the wording does.
