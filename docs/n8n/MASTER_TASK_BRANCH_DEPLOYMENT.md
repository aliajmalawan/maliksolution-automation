# AI EMPLOYEE TASK AUTOMATION inside the Master workflow — local build, staging test, production gates, rollback

Status: **built and validated locally only.** Nothing was imported, published or activated in n8n; the Inbox, `.env`, the database and the queue were not touched. The behaviour described here is verified by `node tests/master_task_branch.js` (static checks + a **simulation**, not an n8n run). The pre-staging safety review (shared error workflow, duplicate protection, execution data, staging side effects) is the source of the rules below.

## Artifacts (git-ignored: they contain the live export's phone numbers and prompts)
| File | What |
|---|---|
| `docs/n8n/malik_master_task_branch_integrated.json` | the whole Master (188 existing nodes unchanged + 39 new), `active:false`. **Production use only**, never for staging |
| `docs/n8n/malik_master_task_branch_nodes_integrated.json` | only the 39 new nodes + their 43 connections. Used for **staging** (into an empty workflow) and for pasting into the live Master |
| `scripts/build_master_task_branch.js` | the build (pinned to the 22 Dec live export, sha256 `d9133f8d…c07270`; refuses any other file) |
| `tests/master_task_branch.js` | static validation + simulation (70 checks); `--report` writes `docs/n8n/MASTER_TASK_BRANCH_REPORT.md` (before/after tables, no secrets) |
The original export in `storage/n8n-backups/` was only read; the folder is in `.gitignore`.

## What the section does
`Nora · Task · Task Webhook` (POST `awan-ai-tasks-nora`, Header Auth `X-Awan-Signature`, **disabled**) → validate the event → refuse unless it is Nora AI explicitly selected → register the event id in the Data Table → duplicate check → answer 200 → report `running` → Nora AI → report `completed` (mandatory `output` + `execution_id`) or `failed` (short, redacted reason).
* Refused with **HTTP 400** before anything is registered or run: Human Hira (`hira-csr-agent`), every other employee, a task without an employee (orchestrator routing), a candidate chosen automatically (`routing.method` not `selected`), a wrong department, a report URL that is not `https://inbox.maliksolution.com/api/n8n/agent-task`, wrong contract version, empty instruction, bad event id. The Inbox treats a 4xx as permanent: the task becomes **Failed**, no retry, nothing is assigned to anyone.
* `ai.task.decision` for Nora is only acknowledged (200).
* HTTP 409 `cancelled` from the Inbox stops the run quietly (on `running`: Nora is not run; on `completed`: the answer is dropped). 409 `approval_pending` stops quietly. 401 / other 4xx: no retry, the execution fails with a hint. 5xx / timeout: running 2 attempts, completed 3, failed 3; a lost `completed` is never turned into `failed`.
* No connection to or from any existing node. Uses the existing "Header Auth account" and "Gateway credits" credentials; no new credential.
* The only network calls the section can make: the **three report HTTP nodes** (always to the validated Inbox report URL) and the OpenAI model call of `Nora AI`.

## NOT implemented — do not rely on it
1. **Approval-resume is NOT implemented.** A task that reaches `needs_approval` cannot be continued by this section; the `ai.task.decision` event is only acknowledged (200) and nothing resumes the work. After an approval the task stays as it is until an administrator acts.
2. **Stale-running timeout is NOT implemented.** Neither this section nor the Inbox times out a Command Center task that stays `Running` (the Inbox's stale-closing only covers `whatsapp-ai`). If n8n fails after `running` was accepted, an administrator must cancel the task by hand.
3. **Duplicate protection is best-effort, not atomic.** The Data Table has no unique constraint in this design; concurrent deliveries of the same event id are tested in staging (below), not proven.
4. Only Nora AI; other employees need their own reviewed branch.
5. No n8n execution of this build has happened. Node options (Data Table timing and `id` ordering, `neverError`, Wait, header handling) are assumed from the simulation.

## Placeholders and fixed values
* **One placeholder:** `REPLACE_WITH_NORA_TASK_EVENTS_TABLE_ID`, in the two Data Table nodes `Nora · Task · Register Event` and `Nora · Task · Read Event Rows`. Staging uses the id of `nora_task_events_stage`; production uses the id of `nora_task_events`. Never the other way round.
* **`ALLOWED_REPORT_HOST = 'inbox.maliksolution.com'`** (Validate Event) and the Nora slug/department constants are **never changed**, not for staging either. Changing the host would make the Header Auth credential send the real `N8N_WEBHOOK_SECRET` to that host.
* Credential references (`Header Auth account`, `Gateway credits`) belong to the n8n instance; check them in the UI after pasting. Verify the Header Auth credential by its **Name** only (`X-Awan-Signature`); never open or reveal its value.

---

# PART 1 — STAGING (new empty workflow; no production Inbox, no customer, no existing Master node)

## Rules
1. **Do not duplicate the Master for staging.** A copy contains the Daily Summary schedule, the Inbox Webhook, WhatsApp, Gmail and send nodes wired to the live credentials; "Execute workflow" or a stray trigger could send real messages. Existing Master WhatsApp, Gmail, Inbox and customer workflows are **never enabled or executed** during staging.
2. Staging is a **new, empty, independent workflow named `STAGING – AI task section`**. It stays **inactive**: never activate it, never publish it, never set an error workflow on it. Use the **Test URL only** (`…/webhook-test/<path>`); the Production URL ignores pinned data and would send real callbacks. (The only exception is the separately approved parallel-duplicate test below, which needs different safeguards.)
3. **Synthetic test data only** (made-up task text, made-up names, no customer data, no real phone numbers).
4. **No staging callback may reach the production Inbox:** the three Report nodes are pinned **before the first test** (step 3 below). Never point the report URL or `ALLOWED_REPORT_HOST` at a test or third-party host.
5. Staging Data Table is **`nora_task_events_stage`**, never the production table.

## Procedure
1. n8n → new empty workflow → rename it `STAGING – AI task section`. Leave it inactive.
2. Import **only** `docs/n8n/malik_master_task_branch_nodes_integrated.json` (Import from file, or paste with Ctrl+V). Check there are 39 nodes (including the note `AI EMPLOYEE TASK AUTOMATION`) and that no Master node is present. In this staging workflow only, set the `Task Webhook` path to `awan-ai-tasks-nora-stage`, so that it can never collide with the production path `awan-ai-tasks-nora` (nothing else in the nodes is edited; the report URL and `ALLOWED_REPORT_HOST` stay as they are).
3. **Pin the three report nodes before anything runs.** On `Nora · Task · Report Running`, `… Report Completed`, `… Report Failed` use *Pin output* with:
   ```json
   [ { "statusCode": 200, "body": { "ok": true } } ]
   ```
   Check that each of the three shows the pin icon. For the cancel test later, replace the Report Running pin with `[ { "statusCode": 409, "body": { "ok": false, "reason": "cancelled" } } ]`.
4. Create the Data Table **`nora_task_events_stage`** (string columns `event_id`, `execution_id`; see "Creating the Data Table" below) and select it in `Register Event` and `Read Event Rows` (replacing the placeholder). Confirm the insert maps `event_id = {{ $json.event_id }}` and `execution_id = {{ $execution.id }}`.
5. Select the existing credentials on the nodes that need them (`Task Webhook`: Header Auth account; `Nora Chat Model`: Gateway credits). Read the credential **name** only.
6. Enable only `Nora · Task · Task Webhook` in this staging workflow and click *Listen for test event* (Test URL).
7. Call the Test URL with synthetic bodies. The secret is typed silently and is never echoed or placed on the command line:
   ```bash
   read -rsp "secret: " S; echo                       # type/paste the value; nothing is shown
   printf 'X-Awan-Signature: %s\n' "$S" > /dev/shm/h  # header file; not on the command line
   curl -s -X POST -H @/dev/shm/h -H 'Content-Type: application/json' --data @body.json "<TEST URL>"
   shred -u /dev/shm/h; unset S
   ```
   `body.json` (synthetic; change `event_id` for every new test):
   ```json
   { "contract_version": 1, "event_id": "stage-evt-0001", "event_type": "ai.task.created",
     "task": { "id": "stage-task-1", "external_id": "stage-task-1", "title": "Staging test", "instruction": "Summarise in two lines: synthetic refund policy test.", "run": 1 },
     "agent": { "slug": "nora-ai-csr", "name": "Nora AI", "department": "Customer Support" },
     "routing": { "method": "selected" },
     "report": { "url": "https://inbox.maliksolution.com/api/n8n/agent-task", "header": "X-Awan-Signature" } }
   ```
   The report URL stays the real Inbox URL (the validation requires it); that is safe **only because the three report nodes are pinned**. The Test URL requires clicking *Listen* before each call.

## Test matrix (all must behave as listed)
| # | Body change | Expected |
|---|---|---|
| 1 | none | HTTP 200 `accepted`; one row in `nora_task_events_stage`; Nora AI runs once; the pinned Report Running then Report Completed; completed body has `output` and `execution_id` |
| 2 | same `event_id` again | 200 `duplicate`; Nora not run; no callback; no new "owner" |
| 3 | new `event_id`, same task | runs again (a manual Retry in the Command Center has a new event id) |
| 4 | `agent.slug = "hira-csr-agent"` | 400; no row; Nora not run; no callback |
| 5 | `agent = null`, `routing.method = "orchestrator"` | 400; same |
| 6 | `routing.method = "department"` (and `"keyword"`) | 400; same |
| 7 | `agent.slug = "sales-agent"` | 400; same |
| 8 | `report.url` on another host / `http://` / with credentials / another path | 400; same |
| 9 | `event_type = "ai.task.decision"` for Nora | 200 acknowledged; nothing runs |
| 10 | Report Running pin = 409 `cancelled` | no Nora run; execution ends quietly (no alert) |
| 11 | wrong or missing `X-Awan-Signature` | 403 from n8n; nothing runs |

## Parallel duplicate-event test (mandatory evidence; needs an explicit owner exception)
**Why it is special:** the Test URL accepts one call per *Listen* click, so six simultaneous deliveries of the same `event_id` cannot be produced with it. A burst needs the workflow's **Production URL**, i.e. a temporarily **active** staging workflow, and pinned data is **ignored** for production executions. This is the one allowed deviation from "inactive + Test URL only", and it is only acceptable with **all** of these safeguards, confirmed by the owner before it starts:
1. In the staging workflow change the webhook **path** to `awan-ai-tasks-nora-stage` (the staging copy only), so it can never collide with the production path `awan-ai-tasks-nora`.
2. **Disable** (not merely pin) the three nodes `Report Running`, `Report Completed`, `Report Failed`. A disabled HTTP node makes **no request at all** and just passes its input on. Verify that all three show as disabled. In this variant the run of the winning execution ends at `Alert Running Not Accepted` (an error in the staging workflow: nothing is sent, **no error workflow is set**, so no alert goes out) and Nora AI does **not** run: the number of executions that reach `Report Running` is the number of runs that passed the duplicate check.
3. Synthetic body only, new event id (e.g. `stage-evt-par01`). The staging workflow is **deactivated right after the burst** and deleted at the end.
4. No existing Master node exists in this workflow (rule 1), so nothing else can fire.
```bash
printf 'X-Awan-Signature: %s\n' "$S" > /dev/shm/h      # S read silently as above
for i in 1 2 3 4 5 6; do curl -s -X POST -H @/dev/shm/h -H 'Content-Type: application/json' --data @body-par.json "https://<n8n host>/webhook/awan-ai-tasks-nora-stage" & done; wait
shred -u /dev/shm/h; unset S
```
Record: how many responses were `duplicate` (expected 5 of 6), how many executions reached `Report Running` (expected exactly 1), how many rows exist for that `event_id` (6 is normal) and whether the row with the lowest `id` belongs to the single run that continued. **If more than one execution continued, duplicate protection is not atomic in this n8n version:** write down the decision (accept: an extra LLM run and an identical second report, no customer message, the Inbox keeps the last `completed`; or block production activation).
**If the owner does not approve the exception, the result stays "unverified"** and gate G4 requires the owner to accept that explicitly.

## Execution-history inspection for webhook-secret exposure (mandatory)
After the tests open **Executions** of the staging workflow and open one execution. Check, **without copying or screenshotting any value**, whether the output of `Task Webhook` contains the incoming headers and whether `x-awan-signature` appears with a readable value; do the same for an error execution. Also note which other data are stored (task instruction, Nora's output, requester name). Record the result:
* secret visible in execution data → the secret is stored in execution history (the live Inbox Webhook very likely behaves the same): this feeds production gate G2 below. Rotating `N8N_WEBHOOK_SECRET` is needed if execution history or exports were ever exposed to someone who should not hold it.
* not visible → note the n8n version/setting that explains it.

## Cleanup
Delete the staging workflow and `nora_task_events_stage` when the tests are finished (they contain only synthetic data, but the execution history may hold the secret header).

## Creating the Data Table (manual, n8n UI)
1. n8n → **Data tables** → *Create data table*.
2. Name: `nora_task_events_stage` (production: `nora_task_events`).
3. Add two columns, both type **string**: `event_id`, `execution_id`. No other column, no index. (`id` is added by n8n; the duplicate check sorts by it.)
4. Open the table and copy its id (URL or table settings); paste it into the two Data Table nodes by selecting the table from the node's list.

---

# PART 2 — PRODUCTION (only after Part 1 and the approval gates; each step needs your explicit approval)

## Mandatory approval gates (nothing is pasted or enabled until all are signed off)
- [ ] **G1 — Shared Error Workflow reviewed.** The Master's `errorWorkflow` is `B5rO9oB82bkE5He8`. **It is unverified:** it is in no local export (the 18 Dec backup shows the Master used `lndyLkKtktwLR6zF`, an email-only handler, and a separate active "Gmail to WhatsApp Alerts" workflow that forwards INBOX emails to a fixed WhatsApp number which is the owner's number in the Master). Export `B5rO9oB82bkE5He8` from n8n and review its nodes: no WhatsApp/customer messaging, no *Execute Workflow* into customer flows, what it sends and to whom, and whether the existing Gmail-to-WhatsApp chain would forward task-failure details (error message up to ~800 characters, execution link). Expect an alert (email and possibly a WhatsApp message to the owner) for every failed task execution and a possible alert storm if the Inbox is down. **The section must not be activated before this review is written down.**
- [ ] **G2 — Execution-data retention decision.** The Master saves all successful and failed executions (`saveDataSuccessExecution: all`, `saveDataErrorExecution: all`, manual executions saved); the settings are workflow-wide and are not changed by this build. The section adds staff task text, title, requester name and Nora's full output to that history, and the webhook's headers may expose the secret (see the staging inspection). Decide and record one of: (a) accept, with a rule that task text contains no customer personal data; (b) shorten the n8n instance's execution retention; (c) host the section in a separate workflow with `saveDataSuccessExecution: none` (error executions still hold input data), instead of inside the Master. Rotate the secret if its exposure is confirmed and not acceptable.
- [ ] **G3 — Access-control decision.** Record who can open n8n executions, credentials and exports, and which Inbox administrators may create Command Center tasks; remove access that is not needed. Backups under `storage/n8n-backups/` stay git-ignored and outside any shared location.
- [ ] **G4 — Staging evidence:** the full test matrix, the parallel duplicate test (its result and the recorded decision, or the owner's explicit acceptance that it stayed unverified) and the execution-history inspection are written down.
- [ ] **G5 — Production Data Table** `nora_task_events` exists (same two string columns) and its id is in both nodes.
- [ ] **G6 — Header Auth credential** verified by name only (`X-Awan-Signature`), and by its working use (recent successful executions of the live Inbox Webhook); the value was never displayed.
- [ ] **G7 — Production queue reviewed:** `SELECT dispatch_status, COUNT(*) FROM ai_task_requests WHERE status='queued' GROUP BY dispatch_status;` — **every Queued task is sent at the next cron minute once the URL exists**; cancel what must not be sent first.
- [ ] **G8 — Inbox prerequisites:** migrations 027/028 (tasks, approvals) and 036 (the `nora-ai-csr` AI employee) are applied and Nora is active — otherwise callbacks are rejected (404 / 409).
- [ ] **G9 — Rollback material ready** (below), and the two limitations above (no approval-resume, no stale-running timeout) are accepted by the owner.

## Preserve the live Master and rollback material (before any change)
1. Export the live Master again right before the change (the 22 Dec export in `storage/n8n-backups/` is the base the build was validated against; if the live workflow was edited since, rebuild against the new export first). Keep the export plus a second copy outside the repository and record its sha256.
2. Optionally make an **inactive** n8n *Duplicate* of the Master as a named backup ("…BACKUP date"). An inactive duplicate registers no webhook; it is a backup only and is **never used for testing**.

## Add the section to the live Master (smallest change)
1. Open the live Master and paste the contents of `…_nodes_integrated.json` (Ctrl+V on the canvas); the new nodes have no trigger that fires while `Task Webhook` is disabled. Nothing existing is edited. Replace the placeholder with the **production** table id; leave `Task Webhook` disabled; save. Saving an active workflow makes n8n re-register its webhooks (the Inbox Webhook for a moment): do it when WhatsApp traffic is low.
2. Compare with `docs/n8n/MASTER_TASK_BRANCH_REPORT.md`: 188 existing nodes unchanged, WhatsApp Trigger still disabled, Inbox Webhook unchanged and enabled.
3. *Alternative* (only if pasting is not possible): import the full `…_integrated.json` as a new inactive workflow, compare, deactivate the old Master, activate the new one (same webhook paths: never both active).

## Activation order
- [ ] All gates G1–G9 signed off.
- [ ] Enable `Task Webhook` and save/activate the Master.
- [ ] Set `N8N_NORA_TASKS_WEBHOOK_URL=https://computech.app.n8n.cloud/webhook/awan-ai-tasks-nora` in the Inbox `.env` (owner only; the Integrations page refuses Nora's webhook). Never put this URL in `N8N_AI_TASKS_WEBHOOK_URL`: that is the shared webhook of the other employees, and the Inbox refuses the same URL in both. Not before the previous items.
- [ ] One test task created by an administrator, Nora AI **explicitly selected**, harmless synthetic instruction: expect Queued → Running → Completed with result and execution id on the task page, and exactly one row for its event id in `nora_task_events`.
- [ ] Watch the first executions and the alerts they cause; keep the cancel button in mind (stuck Running has no timeout).

## Rollback
1. Remove `N8N_AI_TASKS_WEBHOOK_URL` (or clear it in Integrations → n8n): tasks stay Queued, nothing is sent.
2. Disable `Task Webhook` (or delete the 39 `Nora · Task` nodes and the section note) and save; if the whole Master was replaced, re-import the saved export and swap the activation back.
3. Tasks that were Running at that moment: cancel them in the Command Center.
No database or PHP change has to be undone.
