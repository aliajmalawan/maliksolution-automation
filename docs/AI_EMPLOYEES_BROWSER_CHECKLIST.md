# AI Employees — browser verification checklist

**Status: NOT YET PERFORMED.** Every automated test so far runs against the server (HTTP requests, rendered HTML) or against the page scripts in a stubbed environment. **No real browser has opened these pages.** Layout, real microphone permission, the speech engine and live updates in a real tab are therefore *unverified*. Fill in the Result column yourself (Pass / Fail / n/a) and add the date, browser and tester at the bottom.

## Set-up (staging or a local copy, never production data)

* Two administrator accounts (**Admin A** submits, **Admin B** approves) plus one manager and one plain agent.
* Migrations 027, 028, 029 applied; at least three AI employees enabled in different departments; one planned or paused employee.
* `N8N_AI_TASKS_WEBHOOK_URL` pointing at the mock (`tests/mock_n8n.php`) or a staging n8n. For failure cases, a second URL that returns 500.
* Browsers: Chrome or Edge (speech recognition supported), plus Firefox or Safari (speech recognition **not** supported) for the voice fallback.
* Open the developer console; any red error on these pages is a failure.

## 1. AI Employees page (`/ai-employees`, Admin A)

| # | Step | Expected | Result |
|---|---|---|---|
| 1.1 | Open the page | No console errors; nine cards (Total, Active, Available, Busy, Running, Completed, Failed, Pending approvals, Pending tasks); the cards fit without overlap at 1920, 1366 and 390 px width | |
| 1.2 | Compare each card with the database / Task Board | Same numbers (see the definitions in `AI_EMPLOYEES.md` §6b) | |
| 1.3 | Seven departments listed incl. Technical Support and General Administration, both "Planned" with 0 agents | as stated | |

## 2. Agent status

| # | Step | Expected | Result |
|---|---|---|---|
| 2.1 | Look at the availability strip and each agent card | Enabled, Connected, Available, Busy, Offline, Error, Disabled counts add up; an enabled agent that never reported is **Offline**, not Active/Available | |
| 2.2 | Hover or open an agent | The reason for its state is shown (e.g. "no report in 24 h") | |
| 2.3 | Filter by state and search by name | List narrows; clearing restores everyone; the filter survives a refresh tick | |

## 3. New task submission (text)

| # | Step | Expected | Result |
|---|---|---|---|
| 3.1 | Empty instruction, press Submit | Clear validation message; nothing created | |
| 3.2 | Submit a task naming an employee | Appears in "Recent" as Queued (or Running once n8n answers); a task ID is shown | |
| 3.3 | Submit with a department only | Routed to that department's employee or Pending assignment | |
| 3.4 | Submit a task for Technical Support / General Administration | **Pending assignment** with the reason (no employee exists there) — it is not given to anyone else | |
| 3.5 | Double-click Submit | One task, not two | |
| 3.6 | Save as draft, reload the page | Draft is still there (server side, not browser storage); Send works | |
| 3.7 | With the n8n URL unset | Task stays Queued with "n8n not connected"; no fake "Completed" | |

## 4. All Tasks / Task board (`/ai-employees/command-tasks`)

| # | Step | Expected | Result |
|---|---|---|---|
| 4.1 | Tabs All, Drafts, Queued, Running, Awaiting approval, Completed, Failed, Cancelled | Counts on the tabs equal the rows shown | |
| 4.2 | Search by task ID, text, submitter; filter by employee, department, dates | Rows filter correctly; paging works | |
| 4.3 | A task whose instruction contains `<script>alert(1)</script>` | Shown as text; no alert | |

## 5. Task details

| # | Step | Expected | Result |
|---|---|---|---|
| 5.1 | Open a task | Description, employee, department, submitter, dates, start/finish time, routing reason, delivery state | |
| 5.2 | Completed task | Result text and n8n execution ID are shown; a "completed" task without a result is never shown as Completed | |
| 5.3 | Execution history | Submitted → routed → accepted by n8n → each reported step, in order | |

## 6. Approval and rejection (Admin A submits, Admin B decides)

| # | Step | Expected | Result |
|---|---|---|---|
| 6.1 | Make a task reach "Awaiting approval" (n8n reports `needs_approval`) | Status badge and the Pending approvals card +1 within one refresh | |
| 6.2 | As **Admin A** (the submitter) open it | **No Approve button**, a note says another administrator must approve; Reject and Request changes are present | |
| 6.3 | As Admin A call approve anyway (e.g. old tab) | Refused with a clear message; task unchanged | |
| 6.4 | As **Admin B** Approve | Task Running again; history shows Admin B and the time; n8n is notified | |
| 6.5 | Request changes without a note | Refused; with a note → back to Running with the note | |
| 6.6 | Reject with a reason | Task Cancelled; n8n cannot continue it; cannot be approved afterwards; Retry refused | |
| 6.7 | Manager and plain agent open the page / try the buttons | No decision controls; 403 on direct calls | |

## 7. Retry

| # | Step | Expected | Result |
|---|---|---|---|
| 7.1 | Make n8n return 500, submit | Task shows delivery retries; after the last attempt it is Failed with the reason | |
| 7.2 | Restore n8n, press Retry | New run is sent; history shows run 2 | |
| 7.3 | A permanent 4xx from n8n | Failed at once with n8n's status; Retry offered | |

## 8. Voice input

| # | Step | Expected | Result |
|---|---|---|---|
| 8.1 | Chrome/Edge: press the microphone | Browser asks for permission; button shows "listening" | |
| 8.2 | Deny the permission | Clear message explaining how to allow it; no silent failure | |
| 8.3 | Speak a sentence | Transcript appears in the instruction box and is **editable**; Submit sends the edited text | |
| 8.4 | Choose another speech language | Recognition uses it; the choice is remembered | |
| 8.5 | No microphone connected | Clear "no microphone" message | |
| 8.6 | Silence / nothing recognised | "No speech heard" message | |
| 8.7 | Firefox/Safari | Message that this browser does not support speech recognition; typing still works | |
| 8.8 | Attach recording on (if offered) | The task shows a recording; n8n can fetch the signed link | |

## 9. Live status indicator

| # | Step | Expected | Result |
|---|---|---|---|
| 9.1 | Fresh page load | "Data as of HH:MM:SS · refreshing…" then **Live · updated HH:MM:SS** within one interval (15 s) with a green dot | |
| 9.2 | Change data elsewhere (submit as another admin) | Cards change within ~15 s without reloading | |
| 9.3 | Switch to another tab for a minute and back | While hidden nothing is fetched (Network tab quiet); on return it updates at once | |
| 9.4 | Developer tools → Offline for > 40 s | Indicator turns red: **Not updating — last successful update HH:MM:SS** (it must never stay green) | |
| 9.5 | Back online | Returns to Live | |
| 9.6 | Open a dialog or type in a field | Indicator says Paused; numbers still refresh; the page body is not replaced under you | |
| 9.7 | Sign out in another tab, wait one tick | Redirected to login, no error loop | |

## 10. Error messages

Check that each of these shows a human-readable message, not a blank page or raw JSON: submit while signed out; submit with the n8n URL unset; approve something already decided by someone else; assign a Pending task to a planned employee; open a task ID that does not exist; the Command Center before migration 027 ("Setup needed").

---

Tester: ______________  Date: ____________  Browser(s) / versions: ______________________  Environment: ______________

Until this table has been filled in, state "browser verification: not done".
