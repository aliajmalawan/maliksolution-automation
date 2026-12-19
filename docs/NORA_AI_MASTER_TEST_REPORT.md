# Nora AI — test report

| Command | Result |
|---|---|
| `node tests/nora_master_integration.js` (simulation) | **252 passed, 0 failed** |
| `php tests/nora_inbox_contract.php` (real PHP endpoints, temporary DB, mock Graph) | **15 passed, 0 failed** |
| `node tests/nora_workflow.js` | 32 passed |
| `php tests/acceptance.php` | 52 of 52 (743 checks) |
| ai_employee_status, ai_task_commands, csr_agent, rules_assistant, handover, agent_health | 41, 185, 64, 67, 41, 35 passed |
| rules_activation, rules_ai, support_agents, support_dashboard, message_lifecycle | 50, 64, 67, 24, 41 passed |
| failure_handling, security_review, migration_check, n8n_settings | 16, 63, 34, 45 passed |
| `node tests/ai_live_state.js`, `command_center_voice.js` | 12, 39 passed |

Last round (permission gate, PDF gate, texts): simulation, standalone task test, and the PHP suites nora_inbox_contract, handover, csr_agent, message_lifecycle, failure_handling, security_review, ai_task_commands, n8n_settings were run again. The other PHP suites and acceptance are from the previous round; no PHP application file has changed since.
PHP suites run from a clean clone against a temporary MariaDB on port 3317. One run of the new tests failed 1 of 218 because the test's promise pattern matched the question "how we can help"; the pattern was corrected.

## Covered
Preservation of the 189 nodes, settings and connections; structure, references and credential references; task-branch isolation and retry bound; CSR routing to Nora; Urdu, Roman Urdu and English pass-through; Sales, Technical, General and clarify routes; escalation into the Hira flow and the (enabled-in-test) handover call; AI pause, auto-reply off and PHP 409; duplicate events; empty and invalid payloads; first contact; knowledge, model, router and reply API failures; Final Send Gate; task branch success, duplicate, retry and failure. Fake phone numbers only; no message sent.

## Not proven (needs n8n)
- This is a simulation: execution order, node options (`neverError`, `onError`, retries), Data Table behaviour, Wait and import/activation were assumed, not observed.
- The AI was scripted: language understanding, tone, "no invented facts", complaint and urgency recognition and router accuracy are **untested**. Test these with real model calls before activation.
- Whether n8n accepts the placeholder Data Table id on the disabled branch at activation.
- Truly simultaneous deliveries; only the "earlier row wins" rule was tested.

## Permission gate (tested)
Blocked with a visible error: timeout, network failure, HTTP 401 / 404 / 500, invalid JSON, missing `ai_may_reply`, string `"true"`, number `1`, `ok:false` — for a normal chat, an agent pause row and an expired AI handover. Blocked: explicit `false`, human pause, takeover, master switch off, n8n auto off, fresh AI handover. Sent: only explicit boolean `true`. PDF: not sent when paused, switched off or unverifiable.

## Not proven here
Binary attachment passing through `Nora · PDF Permission Gate`, `isExecuted` in the failure check, and error-workflow delivery must be confirmed inside n8n.

## Latest round: owner tool, urgent handover, PDF logging
Simulation 252, standalone task 32, `ai_live_state.js` and `command_center_voice.js`, and the PHP suites nora_inbox_contract (15), handover, csr_agent, message_lifecycle, failure_handling, security_review, ai_task_commands, n8n_settings were run. Acceptance and the remaining PHP suites were not rerun; no PHP application file changed.

Parallel PDF requests were simulated by starting a second execution in the middle of the first. Real n8n concurrency (data table commit visibility, id order), binary pass-through, disabled-tool behaviour and error formats are **not verified**.
