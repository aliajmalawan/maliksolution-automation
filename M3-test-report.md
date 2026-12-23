# M3 approval protection: test report (23 Dec 2026)

Patch: `nora-security-m3-approval.patch`, 29,821 bytes
SHA-256: `5947e4ae07ab182807656fd3b502caf59813ce0c23a5cd17da8d3441e6a9f5eb`
Base: `3cefbf0` + `nora-security-fixes-v2.patch` + `nora-security-followup-m1-m2-l1.patch`

Environment: disposable copy, throwaway MariaDB 10.11, PHP 8.3, mock n8n and mock WhatsApp. No production system, real n8n or XAMPP was used.

## Results
| Run | Result |
|---|---|
| Main suite with M3 | 479 passed, 0 failed (417 before) |
| The same tests without M3 | 40 failed, so the tests detect the bypasses |
| SQL guard removed on purpose | 4 race tests fail |
| Approval marker removed on purpose | 22 tests fail |
| Early check removed on purpose | 0 fail: the SQL guard still blocks everything |
| Controller guard | 28 passed |
| PHP and n8n signature check | 23 passed |
| 14 other suites | all passed |
| `ai_employee_status` | 1 failure, same as before v2 (Windows Node path) |
| `acceptance` | same result as before v2 |
| `rules_activation`, `security_review`, `migration_check` | not run; they already crash in this environment |

## Covered for `nora-ai-csr`, `hira-csr-agent`, `sales-agent` and a stand-in agent
| Path | Result |
|---|---|
| Waiting for approval, then queued, running, completed or cancelled | 409, draft kept |
| Failed while waiting, then anything except failed | 409 until an administrator presses Retry |
| Retry, then running and completed | accepted |
| Retry, and the new run asks again | needs approval again |
| Request changes, then completed (directly, or via running or failed) | 409 |
| Request changes, new draft, approve, completed | accepted |
| Request changes, failed, Retry, completed | 409 until approved |
| Approve, then completed; repeated completed | accepted |
| Failed then completed, when approved or never asked | accepted (Fix 3 preserved) |
| Rejected, then anything | 409 `cancelled`, as before |
| Tasks the workflow created itself: directly, via failed, via cancelled, after rejection | cannot be completed without approval |

Also covered: forged `decision` fields, a late callback with a valid HMAC signature, unknown decision values, a delivery failure recorded by the Inbox, Retry permissions, the four-eyes rule, administrator cancel, and the marker staying hidden from n8n and the task page.

Races, using real row locks: completed or running against a new approval request; failed against a new approval request; a repeated request against a failure; completed against Request changes; completed against Retry.

## Migration
None. The existing `ai_agent_tasks.decision` column (`varchar(10)`) stores an internal value, `pending`, when an approval request ends without a decision. Tasks already waiting are covered without a backfill.

## Rollback
Not committed yet: `git apply -R --index nora-security-m3-approval.patch`. Already committed: `git revert <M3 commit>`.
No database step is required. After a rollback the old page would label leftover `pending` values as "Rejected". To clear them, after a backup and only with the owner's approval:
`UPDATE ai_agent_tasks SET decision=NULL WHERE decision='pending';`
Rolling back reopens the approval bypass.
