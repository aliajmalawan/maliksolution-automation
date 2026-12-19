# Nora AI — test report

| Command | Result |
|---|---|
| `node tests/nora_master_integration.js` | **77 passed, 0 failed** |
| `node tests/nora_workflow.js` (standalone task workflow) | **32 passed, 0 failed** |

First run of the new test: 76 passed, 1 failed. The secret scan matched `sk-` inside node ids such as `nora-task-…`; the pattern was anchored to a word start and the run repeated.

The PHP suites were not run: no PHP file changed.

## Covered
Preservation of the 189 nodes, settings and connections; structure, references and credential references; task-branch isolation and retry bound; CSR routing to Nora; Urdu, Roman Urdu and English pass-through; Sales, Technical, General and clarify routes; escalation into the Hira flow and the (enabled-in-test) handover call; AI pause, auto-reply off and PHP 409; duplicate events; empty and invalid payloads; first contact; knowledge, model, router and reply API failures; Final Send Gate; task branch success, duplicate, retry and failure. Fake phone numbers only; no message sent.

## Not proven (needs n8n)
- This is a simulation: execution order, node options (`neverError`, `onError`, retries), Data Table behaviour, Wait and import/activation were assumed, not observed.
- The AI was scripted: language understanding, tone, "no invented facts", complaint and urgency recognition and router accuracy are **untested**. Test these with real model calls before activation.
- Whether n8n accepts the placeholder Data Table id on the disabled branch at activation.
- Truly simultaneous deliveries; only the "earlier row wins" rule was tested.

## Behaviour confirmed as a pre-existing defect
A conversation with a non-`ai_handover` pause row, or an `ai_handover` row older than 6 h, gets an answer generated but never sent. Kept unchanged, asserted in the test.
